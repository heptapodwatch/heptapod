<?php

declare(strict_types=1);

namespace Heptapod\Addons\Uptime;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckSummaryPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\Http\FetchFailureKind;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailRecoveryEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\Mail\TableBlock;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\SummaryParameters;
use Illuminate\Support\Facades\DB;

final readonly class UptimeCheck implements CheckHistoryProvider, CheckRunPresenter, CheckSummaryPresenter, CheckType, MailEvidenceProvider, MailRecoveryEvidenceProvider
{
    public function __construct(private ListPaging $paging) {}

    public function definition(): CheckDefinition
    {
        $pair = new Field(FieldType::Object, properties: [
            'name' => new Field(FieldType::String, ['required']),
            'value' => new Field(FieldType::Secret, ['present'], allowShortSecret: true),
        ]);
        $headers = new Field(FieldType::Object, properties: [
            'name' => new Field(FieldType::String, ['required', 'regex:/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/']),
            'value' => new Field(FieldType::Secret, ['present', 'not_regex:/[\r\n]/']),
        ]);
        $request = 'uptime.settings.request';
        $response = 'uptime.settings.response';
        $number = new Field(FieldType::Number, ['present', 'nullable', 'min:0']);
        $curl = array_fill_keys(['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'pretransfer_time', 'redirect_time', 'total_time'], $number);
        foreach (['header_size', 'size_download', 'speed_download'] as $key) {
            $curl[$key] = new Field(FieldType::Integer, ['present', 'nullable', 'min:0']);
        }

        return new CheckDefinition(
            CheckKey::Uptime, 'checks.uptime.label', 'activity', 'checks-fast', 60, 60, 2,
            new Schema([
                'location' => new Field(FieldType::String, ['sometimes'], presentation: new FieldPresentation('uptime.location', 'uptime.local_probe')),
                'http_verb' => new Field(FieldType::String, ['sometimes', 'in:GET,HEAD,POST,PUT,PATCH,DELETE,OPTIONS'], presentation: new FieldPresentation('Method', group: $request), default: 'GET', uppercase: true),
                'look_for_string' => new Field(FieldType::String, ['sometimes', 'nullable'], presentation: new FieldPresentation('Body contains', group: $response), default: null),
                'absent_string' => new Field(FieldType::String, ['sometimes', 'nullable'], presentation: new FieldPresentation('Body must not contain', group: $response), default: null),
                'expected_response_headers' => new Field(FieldType::List, ['sometimes'], items: new Field(FieldType::Object, properties: [
                    'name' => new Field(FieldType::String, ['required']),
                    'condition' => new Field(FieldType::String, ['required', 'in:equals,not equals,contains,not contains']),
                    'value' => new Field(FieldType::String, ['present']),
                ]), presentation: new FieldPresentation('Expected response headers', group: $response), default: []),
                'response_body_assertions' => new Field(FieldType::List, ['sometimes', 'nullable', 'max:10'], items: new Field(FieldType::Object, properties: [
                    'path' => new Field(FieldType::String, ['required']),
                    'operator' => new Field(FieldType::String, ['required', 'in:equals,not equals,contains,greater than,less than,exists,does not exist']),
                    'value' => new Field(FieldType::String, ['present_unless:values.response_body_assertions.*.operator,exists,does not exist', 'nullable']),
                ]), presentation: new FieldPresentation('Response body rules', group: $response), default: []),
                'payload' => new Field(FieldType::List, ['sometimes'], items: $pair, presentation: new FieldPresentation('Request fields', group: $request), default: []),
                'raw_payload' => new Field(FieldType::Secret, ['sometimes', 'nullable', 'json'], presentation: new FieldPresentation('Raw request body', group: $request), default: null, allowShortSecret: true),
                'timeout' => new Field(FieldType::Integer, ['sometimes', 'min:1'], presentation: new FieldPresentation('Timeout', group: $request), default: 30),
                'valid_status_codes' => new Field(FieldType::List, ['sometimes', 'min:1'], items: new Field(FieldType::String, ['required', 'regex:/^[1-5][0-9*]{0,2}$/']), presentation: new FieldPresentation('Accepted HTTP statuses', 'uptime.status_codes_help', group: $response), default: ['2*']),
                'max_redirect_count' => new Field(FieldType::Integer, ['sometimes', 'min:0'], presentation: new FieldPresentation('Maximum redirects', group: $request), default: 5),
                'expected_final_redirect_url' => new Field(FieldType::Secret, ['sometimes', 'nullable', 'url:http,https'], presentation: new FieldPresentation('Final redirect URL', group: $response), default: null),
                'http_client_headers' => new Field(FieldType::List, ['sometimes'], items: $headers, presentation: new FieldPresentation('uptime.settings.headers', group: $request), default: []),
                'detect_broken_pages' => new Field(FieldType::Boolean, ['sometimes'], presentation: new FieldPresentation('uptime.settings.detect_broken_pages', 'uptime.settings.detect_broken_pages_help', group: $response), default: true),
            ]),
            new Schema([
                'dns_time_in_seconds' => $number,
                'tcp_time_in_seconds' => $number,
                'ssl_handshake_time_in_seconds' => $number,
                'remote_server_processing_time_in_seconds' => $number,
                'download_time_in_seconds' => $number,
                'total_time_in_seconds' => $number,
                'body_size_in_bytes' => new Field(FieldType::Integer, ['sometimes', 'nullable', 'min:0']),
                'curl' => new Field(FieldType::Object, ['required'], properties: $curl),
                'date' => new Field(FieldType::String, ['required', 'date']),
            ]),
            intervalPresetsMinutes: [1, 5, 15, 60],
        );
    }

    public function history(int $checkId, bool $canViewCapabilities = false): UptimeHistoryData
    {
        $query = DB::table('check_runs')->where('check_id', $checkId);
        // While an incident is open, its own failed attempts; otherwise the last 90 days. Preserve microsecond UTC precision.
        $openSince = DB::table('incidents')->where('check_id', $checkId)->whereNull('resolved_at')->min('first_failure_at');
        $since = is_string($openSince) ? max(CarbonImmutable::parse($openSince)->utc(), now()->subDays(90)->toImmutable()->utc()) : now()->subDays(90)->toImmutable()->utc();
        $failures = $this->paging->paginate((clone $query)->where('ended_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->whereIn('result', [RunResult::Failed->value, RunResult::Errored->value])
            ->orderByDesc('ended_at')->orderByDesc('id'), 'uptime_failures');
        $row = static function (\stdClass $run): array {
            /** @var \stdClass&object{id: int, ended_at: string, result: string, metrics: string|null, evidence: string} $run */
            /** @var array<string, mixed> $metrics */
            $metrics = $run->metrics === null ? [] : json_decode($run->metrics, true, flags: JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $evidence */
            $evidence = json_decode($run->evidence, true, flags: JSON_THROW_ON_ERROR);

            $status = is_int($evidence['status_code'] ?? null) ? $evidence['status_code'] : null;
            $description = $status === null ? null : UptimeSummary::present('causes.http', ['status' => $status]);
            $statusText = $description instanceof CheckRunPresentationPartData ? __($description->key, $description->params) : null;
            if ($statusText !== null && ! is_string($statusText)) {
                throw new \LogicException('HTTP description translation must be text.');
            }

            return [
                'run_id' => $run->id,
                'ended_at' => CarbonImmutable::parse($run->ended_at)->utc()->toIso8601String(),
                'result' => $run->result,
                'status_code' => $status,
                'status_text' => $statusText,
                'reasons' => self::reasons($evidence),
                'total_time_ms' => is_numeric($metrics['total_time_in_seconds'] ?? null) ? (float) $metrics['total_time_in_seconds'] * 1000 : null,
            ];
        };

        $recentFailures = [];
        foreach ($failures->items() as $run) {
            /** @var \stdClass $run */
            $recentFailures[] = $row($run);
        }

        return new UptimeHistoryData($recentFailures, PaginationData::fromPaginator($failures));
    }

    /**
     * Catalog keys naming why a retained attempt did not pass; the run result alone says whether it was Down or a check error.
     * Unknown retained issue strings are not catalog text and are never shown.
     *
     * @param  array<string, mixed>  $evidence
     * @return list<string>
     */
    private static function reasons(array $evidence): array
    {
        $kind = FetchFailureKind::tryFrom(is_string($evidence['failure_kind'] ?? null) ? $evidence['failure_kind'] : '');
        $reasons = [];
        foreach (is_array($evidence['issues'] ?? null) ? $evidence['issues'] : [] as $issue) {
            $reason = match ($issue) {
                'status' => 'uptime.status',
                'required_string' => 'uptime.reason.required_string',
                'absent_string' => 'uptime.reason.absent_string',
                'header' => 'causes.header',
                'redirect_url' => 'causes.redirect_unexpected',
                'body_assertion' => 'causes.body_assertion',
                'body_not_json' => 'uptime.body_not_json',
                'assertion_body_too_large' => 'uptime.assertion_body_too_large',
                'bot_protection' => 'uptime.bot_protection',
                'monitor_outage' => 'uptime.monitor_outage_reason',
                'response_too_large' => 'causes.outbound.too_large',
                'empty_page' => 'uptime.reason.empty_page',
                'error_page' => 'uptime.reason.error_page',
                'redirect_limit' => 'uptime.redirect_limit',
                'redirect_blocked' => 'uptime.redirect_blocked',
                'private_target' => 'causes.outbound.private_target',
                'connection' => match ($kind) {
                    FetchFailureKind::Timeout, FetchFailureKind::Tls, FetchFailureKind::Dns, FetchFailureKind::Connect,
                    FetchFailureKind::InvalidRequest => 'causes.outbound.'.$kind->value,
                    default => 'causes.connection',
                },
                default => null,
            };
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }

    public function presentSummary(string $summary, array $params): CheckRunPresentationPartData
    {
        return UptimeSummary::present($summary, $params);
    }

    public function presentRun(CheckRunPresentationInput $run): CheckRunPresentationData
    {
        $part = $this->presentSummary($run->summary, $run->summaryParams);

        return new CheckRunPresentationData([$part], history_label: match ($part->key) {
            'uptime.status' => $part->withKey('checks.history.http_status'),
            'uptime.page_empty' => new CheckRunPresentationPartData('uptime.reason.empty_page'),
            'uptime.page_smaller' => new CheckRunPresentationPartData('uptime.reason.smaller_page'),
            default => null,
        }, details: [...$this->pageSize($run), ...$this->retryDetails($run->evidence)]);
    }

    /** @return list<CheckRunPresentationPartData> */
    private function pageSize(CheckRunPresentationInput $run): array
    {
        $size = $run->metrics['body_size_in_bytes'] ?? null;

        return is_int($size) ? [new CheckRunPresentationPartData('uptime.page_size', ['size_in_bytes' => $size])] : [];
    }

    /**
     * Names the failed first request of a retried run: always when the retry passed, and when the retry failed differently.
     *
     * @param  array<string, mixed>  $evidence
     * @return list<CheckRunPresentationPartData>
     */
    private function retryDetails(array $evidence): array
    {
        $first = $evidence['first_attempt'] ?? null;
        if (! is_array($first)) {
            return [];
        }
        /** @var array<string, mixed> $first */
        $passed = ($evidence['issues'] ?? null) === [];
        if (! $passed && array_all(['status_code', 'issues', 'failure_kind'], static fn (string $key): bool => ($first[$key] ?? null) === ($evidence[$key] ?? null))) {
            return [];
        }
        $status = $first['status_code'] ?? null;

        return [
            new CheckRunPresentationPartData($passed ? 'uptime.passed_on_retry' : 'uptime.failed_before_retry'),
            ...(is_int($status) ? [new CheckRunPresentationPartData('causes.http', ['status' => $status])] : []),
            ...array_map(static fn (string $key): CheckRunPresentationPartData => new CheckRunPresentationPartData($key), array_values(array_diff(self::reasons($first), ['uptime.status']))),
        ];
    }

    public function namesCheck(string $key): bool
    {
        return false;
    }

    public function mailEventPhrases(): array
    {
        return [
            'site.down' => 'uptime.mail_event.site.down',
            'site.recovered' => 'uptime.mail_event.site.recovered',
            'check.failing' => 'uptime.mail_event.check.failing',
            'check.warning' => 'uptime.mail_event.check.warning',
            'check.recovered' => 'uptime.mail_event.check.recovered',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'incident.opened' => ['failed' => MailTone::Down, 'errored-or-timed-out' => MailTone::CheckError],
            'incident.cause_changed' => ['failed' => MailTone::Down, 'errored-or-timed-out' => MailTone::CheckError],
            'check.result_changed' => ['failed' => MailTone::Down, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Warning, 'succeeded' => MailTone::Recovered],
            'incident.still_down' => ['failed' => MailTone::Down],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $reason = $this->presentSummary($run->summary, $run->summaryParams);
        $result = __($reason->key, SummaryParameters::localizedMeasurements($reason->params, $locale), $locale);
        $seconds = $run->metrics['total_time_in_seconds'] ?? null;
        $response = is_numeric($seconds) ? round((float) $seconds * 1000).' ms' : __('uptime.mail_no_response', locale: $locale);

        // Opening snapshots retain the accepted attempt, not the preceding retries.
        return [new TableBlock(__('uptime.mail_last_attempt', locale: $locale),
            [__('uptime.mail_time', locale: $locale), __('uptime.mail_result', locale: $locale), __('uptime.mail_response', locale: $locale)],
            [[new Cell($observedAt->setTimezone($timezone)->format('H:i:s T'), mono: true), new Cell($result, mono: true, tone: $run->result === RunResult::Warning ? MailTone::Warning : MailTone::Down), new Cell($response, mono: true)]])];
    }

    public function mailRecoveryEvidence(CheckRunPresentationInput $opening, CarbonImmutable $openedAt, ?CheckRunPresentationInput $recovery, CarbonImmutable $recoveredAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $before = $this->presentSummary($opening->summary, $opening->summaryParams);
        $beforeText = __($before->key, SummaryParameters::localizedMeasurements($before->params, $locale), $locale);
        $afterText = __('uptime.mail_recovery_confirmed', locale: $locale);
        if ($recovery instanceof CheckRunPresentationInput) {
            $status = $recovery->evidence['status_code'] ?? null;
            if ($status !== null && ! is_int($status)) {
                throw new \LogicException('Recovery status must be an integer.');
            }
            if ($status !== null) {
                $after = $this->presentSummary('causes.http', ['status' => $status]);
                $afterText = __($after->key, $after->params, $locale);
            }
            $seconds = $recovery->metrics['total_time_in_seconds'] ?? null;
            if ($seconds !== null && ! is_int($seconds) && ! is_float($seconds)) {
                throw new \LogicException('Recovery response time must be numeric.');
            }
            if ($seconds !== null) {
                $afterText .= ' · '.round($seconds * 1000).' ms';
            }
        }

        return [new FactsBlock(__('uptime.mail_what_changed', locale: $locale), [
            ['label' => __('uptime.mail_at_opening', locale: $locale), 'value' => new Cell($beforeText.' · '.$openedAt->setTimezone($timezone)->format('H:i T'), mono: true)],
            ['label' => __('uptime.mail_at_recovery', locale: $locale), 'value' => new Cell($afterText.' · '.$recoveredAt->setTimezone($timezone)->format('H:i T'), mono: true, tone: MailTone::Recovered)],
        ])];
    }

    public function persistence(): ?RunPersistence
    {
        return null;
    }
}
