<?php

declare(strict_types=1);

namespace Heptapod\Addons\Domain;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckDetailProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\LatestRunEvidence;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;

final readonly class DomainCheck implements CheckDetailProvider, CheckRunPresenter, CheckType, MailEvidenceProvider
{
    public function __construct(private DomainPersistence $store) {}

    public function detail(int $checkId, ?LatestRunEvidence $latestRun = null): ?DomainSnapshot
    {
        return ! $latestRun instanceof LatestRunEvidence || $latestRun->observationEvidence() === []
            ? null : DomainSnapshot::from($latestRun->observationEvidence());
    }

    public function namesCheck(string $key): bool
    {
        return ! in_array($key, ['checks.presentation.domain_valid_until', 'domain.registry_does_not_publish', 'domain.private_suffix'], true);
    }

    public function presentRun(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        $changes = [];
        foreach (['domain.expiry_changed' => 'Domain expiry changed', 'domain.registration_changed' => 'Domain registration changed'] as $type => $key) {
            if ($run->eventPayload($type) !== null) {
                $changes[] = new CheckRunPresentationPartData($key);
            }
        }
        if ($changes !== [] && $run->result === RunResult::Succeeded) {
            return new CheckRunPresentationData($changes);
        }
        if ($run->metrics === null) {
            return in_array($run->result, [RunResult::Warning, RunResult::Failed], true) && $changes !== []
                ? new CheckRunPresentationData([new CheckRunPresentationPartData($run->summary, $run->summaryParams)], changes: $changes) : null;
        }
        $metrics = DomainMetrics::from($run->metrics);
        $key = match ($run->summary) {
            'domain.valid' => 'checks.presentation.domain_valid_until',
            'domain.expires_soon' => 'checks.presentation.domain_expires',
            'domain.expired' => 'checks.presentation.domain_expired',
            default => null,
        };

        $part = $key === null || $metrics->expires_at === null ? null : new CheckRunPresentationPartData($key, ['date' => $metrics->expires_at]);
        if (in_array($run->result, [RunResult::Warning, RunResult::Failed], true) && $changes !== []) {
            return new CheckRunPresentationData([$part ?? new CheckRunPresentationPartData($run->summary, $run->summaryParams)], changes: $changes);
        }

        return $part instanceof CheckRunPresentationPartData ? new CheckRunPresentationData([$part]) : null;
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'domain.mail_event.check.failing',
            'check.warning' => 'domain.mail_event.check.warning',
            'check.recovered' => 'domain.mail_event.check.recovered',
            'domain.expiry_changed' => 'domain.mail_event.domain.expiry_changed',
            'domain.registration_changed' => 'domain.mail_event.domain.registration_changed',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'domain.expiry_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Changed, 'succeeded' => MailTone::Changed],
            'domain.registration_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Changed, 'succeeded' => MailTone::Changed],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $evidence = $run->observationEvidence();
        if ($evidence === []) {
            return [];
        }
        $snapshot = DomainSnapshot::from($evidence);
        $expiry = __('domain.mail_unpublished', locale: $locale);
        if ($snapshot->expires_at !== null) {
            $date = CarbonImmutable::parse($snapshot->expires_at)->setTimezone($timezone);
            $date->locale($locale);
            $comparisonTime = $snapshot->date_precision === 'day' ? $observedAt->startOfDay() : $observedAt;
            $days = (int) $comparisonTime->diffInDays($date);
            $expiry = $date->isoFormat('ll').' · '.trans_choice('domain.mail_days', $days, ['days' => $days], $locale);
        }

        $sourceKey = match ($snapshot->source) {
            'rdap' => 'domain.mail_source.rdap', 'whois' => 'domain.mail_source.whois',
            default => throw new \LogicException('Unknown retained domain source.'),
        };
        $precisionKey = match ($snapshot->date_precision) {
            'exact' => 'domain.mail_precision.exact', 'day' => 'domain.mail_precision.day',
            default => throw new \LogicException('Unknown retained domain precision.'),
        };
        $source = __($sourceKey, locale: $locale);
        $precision = __($precisionKey, locale: $locale);
        if (! is_string($source) || $source === $sourceKey || ! is_string($precision) || $precision === $precisionKey) {
            throw new \LogicException('Missing retained domain source or precision label.');
        }

        return [new FactsBlock(__('domain.mail_registration', locale: $locale), [
            ['label' => __('domain.mail_domain', locale: $locale), 'value' => new Cell($snapshot->domain, mono: true)],
            ['label' => __('domain.mail_expires', locale: $locale), 'value' => new Cell($expiry, tone: $run->result === RunResult::Failed ? MailTone::Failed : ($run->result === RunResult::Warning ? MailTone::Warning : null))],
            ['label' => __('domain.mail_registrar', locale: $locale), 'value' => new Cell($snapshot->registrar ?? __('domain.mail_unpublished', locale: $locale))],
            ['label' => __('domain.mail_source', locale: $locale), 'value' => new Cell($source.' · '.$precision)],
        ])];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::Domain, 'checks.domain.label', 'globe',
            'checks-fast', 120, 86400, 1,
            new Schema(['expires_soon_threshold_in_days' => new Field(FieldType::Integer, ['sometimes', 'min:0'], presentation: new FieldPresentation('domain.threshold'), default: 30)]),
            new Schema([
                'expires_at' => new Field(FieldType::String, ['present', 'nullable', 'date']),
                'not_supported_reason' => new Field(FieldType::String, ['present', 'nullable', 'in:registry_does_not_publish,lookup_unavailable']),
            ]),
            emittedEvents: ['domain.expiry_changed', 'domain.registration_changed'],
            detailDataClass: DomainSnapshot::class,
            intervalPresetsMinutes: [360, 720, 1440, 10080],
        );
    }

    public function persistence(): RunPersistence
    {
        return $this->store;
    }
}
