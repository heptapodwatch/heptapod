<?php

declare(strict_types=1);

namespace Heptapod\Addons\CertificateHealth;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckDetailProvider;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\LatestRunEvidence;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\DiffBlock;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\Mail\NoteBlock;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\TlsFailureReason;

final readonly class CertificateHealthCheck implements CheckDetailProvider, CheckHistoryProvider, CheckRunPresenter, CheckType, MailEvidenceProvider
{
    public function __construct(private CertificatePersistence $store) {}

    public function detail(int $checkId, ?LatestRunEvidence $latestRun = null): ?CertificateSnapshot
    {
        return ! $latestRun instanceof LatestRunEvidence || $latestRun->observationEvidence() === []
            ? null : CertificateSnapshot::from($latestRun->observationEvidence());
    }

    public function history(int $checkId, bool $canViewCapabilities = false): CertificateTimelineData
    {
        $timeline = $this->store->timeline($checkId);
        $observations = $timeline->observations;
        foreach ($observations as $index => &$observation) {
            $previous = $observations[$index + 1] ?? null;
            $observation['history_label'] = null;
            if ($observation['changed'] === true && $previous !== null) {
                $observation['history_label'] = $observation['names'] !== [] && $previous['names'] !== [] && $observation['names'] !== $previous['names']
                    ? new CheckRunPresentationPartData('checks.history.certificate_changed_names', ['current' => implode(', ', $observation['names']), 'previous' => implode(', ', $previous['names'])])
                    : ($observation['valid_until'] !== null && $previous['valid_until'] !== null && $observation['valid_until'] > $previous['valid_until']
                        ? new CheckRunPresentationPartData('checks.history.certificate_renewed', ['date' => $observation['valid_until']])
                        : new CheckRunPresentationPartData('checks.history.certificate_changed'));
            }
        }
        unset($observation);

        return new CertificateTimelineData($observations);
    }

    public function namesCheck(string $key): bool
    {
        return $key !== 'certificate_health.not_https';
    }

    public function presentRun(CheckRunPresentationInput $run): CheckRunPresentationData
    {
        $change = $run->eventPayload('certificate_health.certificate_changed') === null ? null : new CheckRunPresentationPartData('checks.history.certificate_changed');
        if ($change instanceof CheckRunPresentationPartData && $run->result === RunResult::Succeeded) {
            return new CheckRunPresentationData([$change]);
        }
        // The native classifier's accepted reason is presented as stored, never replaced by facts from a newer certificate;
        // a reason only a newer release knows keeps its own key without a short form.
        $tls = array_find(TlsFailureReason::cases(), static fn (TlsFailureReason $reason): bool => $run->summary === 'causes.tls.'.$reason->value || str_starts_with($run->summary, 'causes.tls.'.$reason->value.'_'));

        // "Expires in 1 day": the expiry headline pluralizes on its day count.
        $params = $run->summary === 'causes.certificate_expiry' && is_int($run->summaryParams['days'] ?? null)
            ? [...$run->summaryParams, 'count' => $run->summaryParams['days']] : $run->summaryParams;
        $parts = [new CheckRunPresentationPartData($run->summary, $params, shortKey: $tls === null ? null : 'certificate_health.short.'.$tls->value)];

        return new CheckRunPresentationData($parts, changes: $change instanceof CheckRunPresentationPartData && in_array($run->result, [RunResult::Warning, RunResult::Failed], true) ? [$change] : []);
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'certificate_health.mail_event.check.failing',
            'check.warning' => 'certificate_health.mail_event.check.warning',
            'check.recovered' => 'certificate_health.mail_event.check.recovered',
            'certificate.expiring' => 'certificate_health.mail_event.certificate.expiring',
            'certificate_health.certificate_changed' => 'certificate_health.mail_event.certificate_health.certificate_changed',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'certificate_health.certificate_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Changed, 'succeeded' => MailTone::Changed],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        if ($event->type === 'certificate_health.certificate_changed') {
            $lines = [];
            foreach (['old' => '-', 'new' => '+'] as $side => $sign) {
                $certificate = $event->payload[$side] ?? null;
                if (! is_array($certificate) || ! is_string($certificate['fingerprint'] ?? null) || ! is_string($certificate['issuer'] ?? null) || ! is_string($certificate['valid_to'] ?? null)) {
                    throw new \LogicException('Certificate change requires retained fingerprint, issuer and expiry.');
                }
                $date = CarbonImmutable::parse($certificate['valid_to'])->setTimezone($timezone);
                $date->locale($locale);
                $lines[] = ['sign' => $sign, 'text' => $certificate['issuer'].' · '.$date->isoFormat('ll').' · '.$certificate['fingerprint'], 'tone' => MailTone::Changed];
            }

            return [new DiffBlock(__('certificate_health.mail_changed', locale: $locale), $lines)];
        }
        $evidence = $run->observationEvidence();
        if ($evidence === []) {
            return [];
        }
        $snapshot = CertificateSnapshot::from($evidence);
        $details = $snapshot->certificate_details;
        if ($details === null) {
            return [new NoteBlock(__('certificate_health.mail_no_certificate', locale: $locale))];
        }
        $host = $run->summaryParams['host'] ?? null;
        $rows = [];
        if (is_string($host)) {
            $rows[] = ['label' => __('certificate_health.mail_host', locale: $locale), 'value' => new Cell($host, mono: true)];
        }
        $names = array_values(array_unique([$details['domain'], ...$details['additional_domains']]));
        $until = CarbonImmutable::parse($details['valid_until'])->setTimezone($timezone);
        $until->locale($locale);
        $days = (int) $observedAt->diffInDays($until);
        $rows[] = ['label' => __('certificate_health.mail_names', locale: $locale), 'value' => new Cell(implode(', ', $names), mono: true, tone: str_starts_with($run->summary, 'causes.tls.name_mismatch') ? MailTone::Failed : null)];
        $rows[] = ['label' => __('certificate_health.mail_issuer', locale: $locale), 'value' => new Cell($details['issuer'])];
        $rows[] = ['label' => __('certificate_health.mail_valid_until', locale: $locale), 'value' => new Cell($until->isoFormat('ll').' · '.trans_choice('certificate_health.mail_days', $days, ['days' => $days], $locale), tone: $days < 0 ? MailTone::Failed : null)];

        return [new FactsBlock(__('certificate_health.mail_served', locale: $locale), $rows)];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::CertificateHealth, 'checks.certificate_health.label', 'shield-check',
            'checks-fast', 30, 3600, 1,
            new Schema(['expires_soon_threshold_in_days' => new Field(FieldType::Integer, ['sometimes', 'min:0'], presentation: new FieldPresentation('certificate_health.threshold'), default: 14)]),
            new Schema([
                'issuer' => new Field(FieldType::String, ['present', 'nullable']),
                'fingerprint' => new Field(FieldType::String, ['present', 'nullable']),
                'is_valid' => new Field(FieldType::Boolean, ['required']),
            ]),
            emittedEvents: ['certificate_health.certificate_changed'],
            requiresHttps: true,
            detailDataClass: CertificateSnapshot::class,
            intervalPresetsMinutes: [60, 360, 1440, 10080],
        );
    }

    public function persistence(): RunPersistence
    {
        return $this->store;
    }
}
