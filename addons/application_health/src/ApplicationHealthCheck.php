<?php

declare(strict_types=1);

namespace Heptapod\Addons\ApplicationHealth;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\HealthProbeEvaluator;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\Mail\NoteBlock;
use Heptapod\Contracts\Mail\TableBlock;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use OhDear\HealthCheckResults\CheckResults;

final readonly class ApplicationHealthCheck implements CheckHistoryProvider, CheckRunPresenter, CheckType, HealthProbeEvaluator, MailEvidenceProvider
{
    /** Spatie security advisories v1.2 nests to depth 4; 8 accommodates structured metadata while stopping deep nesting. */
    public const int MaxMetaDepth = 8;

    /** Total key/element entries across all components' metadata; 100+ advisory packages use ~1,000 entries. */
    public const int MaxMetaEntries = 4000;

    /** Per-component serialized metadata byte budget; accommodates hundreds of real security advisories. */
    public const int MaxMetaBytes = 128 * 1024;

    /** Aggregate serialized metadata byte budget across all components in one response. */
    public const int MaxTotalMetaBytes = 128 * 1024;

    public function __construct(private ApplicationHealthPersistence $store) {}

    public function history(int $checkId, bool $canViewCapabilities = false): ApplicationHealthDetailData
    {
        return $this->store->detail($checkId);
    }

    public function probeComponentCount(string $body, CarbonImmutable $now): ?int
    {
        if (! json_validate($body, 64)) {
            return null;
        }
        $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || array_is_list($payload)) {
            return null;
        }
        /** @var array<string, mixed> $payload */
        $validated = $this->validatedPayload($payload);
        if ($validated === null || $validated['finishedAt'] > $now->getTimestamp() + $this->limit('clock_skew_seconds', 0)
            || $validated['finishedAt'] < $now->getTimestamp() - $this->limit('stale_after_seconds', 1)) {
            return null;
        }
        $metaEntries = 0;
        $metaBytes = 0;
        foreach ($validated['checkResults'] as $item) {
            if (isset($item['meta']) && $this->checkMetaBounds($item['meta'], $metaEntries, $metaBytes) !== null) {
                return null;
            }
        }

        return count(CheckResults::fromJson(json_encode($validated, JSON_THROW_ON_ERROR))->checkResults());
    }

    public function namesCheck(string $key): bool
    {
        return str_starts_with($key, 'application_health.presentation.failed');
    }

    public function presentRun(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        $observation = $run->observationEvidence();
        if ($run->result === RunResult::Errored || $observation === []) {
            return null;
        }
        $evidence = ApplicationHealthEvidence::from($observation);
        if ($run->event?->componentId !== null) {
            $component = array_find($evidence->components, static fn (ApplicationHealthComponent $component): bool => $component->id === $run->event->componentId);

            return $component === null ? null : new CheckRunPresentationData([new CheckRunPresentationPartData('application_health.presentation.component', ['name' => $component->name, 'message' => $component->notificationMessage !== '' ? $component->notificationMessage : $component->shortSummary],
                untrusted: ['name' => 'component', 'message' => 'component_message'])]);
        }
        $failed = array_values(array_filter($evidence->components, static fn (ApplicationHealthComponent $component): bool => $component->latest_result === 'failed'));
        if ($failed === []) {
            return null;
        }
        $advisories = count($failed) === 1 && $failed[0]->name === SecurityAdvisoryData::Component ? SecurityAdvisoryData::parseSpatieMeta($failed[0]->meta) : [];
        if ($advisories !== []) {
            $packages = array_values(array_unique(array_map(static fn (SecurityAdvisoryData $advisory): string => $advisory->package, $advisories)));
            $visible = CheckRunPresentationData::headlineCount(count($packages), 2);
            $remaining = count($packages) - $visible;

            return new CheckRunPresentationData([new CheckRunPresentationPartData($remaining >= 2 ? 'application_health.presentation.advisories_more' : 'application_health.presentation.advisories', [
                'count' => count($advisories), 'packages' => implode(', ', array_slice($packages, 0, $visible)), 'remaining' => $remaining,
            ], untrusted: ['packages' => 'advisory_packages'])]);
        }

        $visible = CheckRunPresentationData::headlineCount(count($failed), 2);
        $remaining = count($failed) - $visible;

        return new CheckRunPresentationData([new CheckRunPresentationPartData($remaining >= 2 ? 'application_health.presentation.failed_more' : 'application_health.presentation.failed', [
            'count' => count($failed), 'total' => count($evidence->components),
            'names' => implode(', ', array_map(static fn (ApplicationHealthComponent $component): string => $component->name, array_slice($failed, 0, $visible))),
            'remaining' => $remaining,
        ], untrusted: ['names' => 'failing_components'])]);
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'application_health.mail_event.check.failing',
            'check.warning' => 'application_health.mail_event.check.warning',
            'check.recovered' => 'application_health.mail_event.check.recovered',
            'application_health.component_changed' => 'application_health.mail_event.application_health.component_changed',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'application_health.component_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Warning, 'succeeded' => MailTone::Changed],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $observation = $run->observationEvidence();
        if ($observation === []) {
            $message = $event->payload['notificationMessage'] ?? $event->payload['shortSummary'] ?? null;

            return is_string($message) && $message !== '' ? [new NoteBlock(mb_strcut($message, 0, 1024, 'UTF-8'))] : [];
        }
        $evidence = ApplicationHealthEvidence::from($observation);
        $components = $event->componentId === null
            ? array_values(array_filter($evidence->components, static fn (ApplicationHealthComponent $component): bool => in_array($component->latest_result, ['failed', 'warning'], true)))
            : array_values(array_filter($evidence->components, static fn (ApplicationHealthComponent $component): bool => $component->id === $event->componentId));
        if ($components === []) {
            return [new NoteBlock(__($run->summary, $run->summaryParams, $locale))];
        }
        $rows = [];
        foreach (array_slice($components, 0, 5) as $component) {
            $label = $component->name === SecurityAdvisoryData::Component ? __('application_health.mail_security_advisories', locale: $locale) : ($component->label !== '' ? $component->label : $component->name);
            if (! is_string($label)) {
                throw new \LogicException('Application health component label must be text.');
            }
            // Health messages use Markdown backticks for package and service names.
            $rows[] = [new Cell($label, keepOnOneLine: true), new Cell(mb_strcut($component->notificationMessage !== '' ? $component->notificationMessage : $component->shortSummary, 0, 1024, 'UTF-8'), tone: $component->latest_result === 'failed' ? MailTone::Failed : ($component->latest_result === 'warning' ? MailTone::Warning : MailTone::Recovered), inlineCode: true)];
        }
        $healthy = count(array_filter($evidence->components, static fn (ApplicationHealthComponent $component): bool => $component->latest_result === 'succeeded'));

        $more = count($components) > count($rows) ? __('application_health.mail_more', ['count' => count($components) - count($rows)], $locale) : ($event->componentId === null && $healthy > 0 ? __('application_health.mail_healthy', ['count' => $healthy], $locale) : null);
        if ($more !== null && ! is_string($more)) {
            throw new \LogicException('Application health more label must be text.');
        }

        return [new TableBlock(__('application_health.mail_results', locale: $locale), [__('application_health.mail_check', locale: $locale), __('application_health.mail_result', locale: $locale)], $rows, $more)];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::ApplicationHealth, 'checks.application_health.label', 'heart-pulse',
            'checks-fast', 30, 60, 1,
            new Schema([
                'result_url' => new Field(FieldType::String, ['required', 'url:http,https', 'max:2048'], presentation: new FieldPresentation('application_health.result_url'), targetUrl: true),
                'secret' => new Field(FieldType::Secret, ['required', 'max:10000', 'not_regex:/[\r\n]/'], presentation: new FieldPresentation('application_health.secret')),
                'headers' => new Field(FieldType::List, ['sometimes', 'max:100'], items: new Field(FieldType::Object, properties: [
                    'name' => new Field(FieldType::String, ['required', 'max:255', 'regex:/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', 'not_regex:/^oh-dear-health-check-secret$/i']),
                    'value' => new Field(FieldType::Secret, ['present', 'max:10000', 'not_regex:/[\r\n]/']),
                ]), default: []),
            ]),
            new Schema([
                'succeeded' => new Field(FieldType::Integer, ['required', 'min:0']),
                'warning' => new Field(FieldType::Integer, ['required', 'min:0']),
                'failed' => new Field(FieldType::Integer, ['required', 'min:0']),
                'finished_at' => new Field(FieldType::Integer, ['present', 'nullable', 'min:1']),
                'response_time_in_seconds' => new Field(FieldType::Number, ['present', 'nullable', 'min:0']),
            ]), emittedEvents: ['application_health.component_changed'], recommended: false,
            intervalPresetsMinutes: [1, 5, 15, 60],
        );
    }

    public function persistence(): RunPersistence
    {
        return $this->store;
    }

    /** @param array<string, mixed> $payload
     * @return array{finishedAt: int, checkResults: array<int|string, array{name: string, meta?: array<int|string, mixed>}>}|null
     */
    private function validatedPayload(array $payload): ?array
    {
        $validator = Validator::make($payload, [
            'finishedAt' => ['required', 'integer:strict', 'min:1'],
            'checkResults' => ['present', 'array', 'max:'.$this->limit('max_components', 1, 1000)],
            'checkResults.*' => ['required', 'array:name,label,status,notificationMessage,shortSummary,meta'],
            'checkResults.*.name' => ['required', 'string', 'max:255', 'distinct:strict'],
            'checkResults.*.label' => ['sometimes', 'string', 'max:255'],
            'checkResults.*.status' => ['required', 'string', 'max:255'],
            'checkResults.*.notificationMessage' => ['sometimes', 'string', 'max:10000'],
            'checkResults.*.shortSummary' => ['sometimes', 'string', 'max:10000'],
            'checkResults.*.meta' => ['sometimes', 'array'],
        ]);
        if ($validator->fails()) {
            return null;
        }
        /** @var array{finishedAt: int, checkResults: array<int|string, array{name: string, meta?: array<int|string, mixed>}>} $validated */
        $validated = $validator->validated();

        return $validated;
    }

    private function limit(string $key, int $min, int $max = PHP_INT_MAX): int
    {
        $value = Config::get('application_health.'.$key);
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException('Invalid application health limit: '.$key);
        }

        return $value;
    }

    /** @param array<int|string, mixed> $meta
     * @return 'invalid_payload'|'response_too_large'|null
     */
    private function checkMetaBounds(array $meta, int &$totalEntries, int &$totalBytes): ?string
    {
        $reason = $this->walkMetaBounds($meta, 1, $totalEntries);
        if ($reason !== null) {
            return $reason;
        }
        $bytes = strlen(json_encode($meta, JSON_THROW_ON_ERROR));
        $totalBytes += $bytes;
        if ($bytes > self::MaxMetaBytes || $totalBytes > self::MaxTotalMetaBytes) {
            return 'response_too_large';
        }

        return null;
    }

    /** @param array<int|string, mixed> $meta
     * @return 'invalid_payload'|'response_too_large'|null
     */
    private function walkMetaBounds(array $meta, int $depth, int &$totalEntries): ?string
    {
        if ($depth > self::MaxMetaDepth) {
            return 'invalid_payload';
        }
        foreach ($meta as $value) {
            $totalEntries++;
            if ($totalEntries > self::MaxMetaEntries) {
                return 'response_too_large';
            }
            if (is_array($value)) {
                $reason = $this->walkMetaBounds($value, $depth + 1, $totalEntries);
                if ($reason !== null) {
                    return $reason;
                }
            }
        }

        return null;
    }
}
