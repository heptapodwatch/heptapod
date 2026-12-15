<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** What the engine stages and accepts for CertificatePersistence's tables in production (engine/crates/checks/src/certificate_health/persistence.rs), for tests and the review seeders. */
final readonly class CertificateHealthStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'snapshot' || count($rows) !== 1) {
            throw new \InvalidArgumentException('Certificate persistence requires one snapshot row.');
        }
        $snapshot = Validator::make($rows[0], [
            'certificate_details' => ['present', 'nullable', 'array:fingerprint,issuer,issuer_organization,domain,additional_domains,valid_from,valid_until,signature_algorithm,is_valid', 'required_array_keys:fingerprint,issuer,domain,additional_domains,valid_from,valid_until,signature_algorithm,is_valid'],
            'certificate_details.fingerprint' => ['required_with:certificate_details', 'string', 'size:64'],
            'certificate_details.issuer' => ['sometimes', 'string'],
            'certificate_details.issuer_organization' => ['sometimes', 'nullable', 'string'],
            'certificate_details.domain' => ['sometimes', 'string'],
            'certificate_details.additional_domains' => ['sometimes', 'array', 'list'],
            'certificate_details.additional_domains.*' => ['string'],
            'certificate_details.valid_from' => ['required_with:certificate_details', 'date'],
            'certificate_details.valid_until' => ['required_with:certificate_details', 'date'],
            'certificate_details.signature_algorithm' => ['required_with:certificate_details', 'string'],
            'certificate_details.is_valid' => ['required_with:certificate_details', 'boolean:strict'],
            'certificate_checks' => ['required', 'array', 'list', 'max:4'],
            'certificate_checks.*' => ['array:type,passed,label'],
            'certificate_checks.*.type' => ['required', 'string'],
            'certificate_checks.*.passed' => ['required', 'boolean:strict'],
            'certificate_checks.*.label' => ['required', 'string'],
            'certificate_chain_issuers' => ['present', 'array', 'list', 'max:20'],
            'certificate_chain_issuers.*' => ['string'],
        ])->validate();
        SnapshotStaging::stage('certificate_health_snapshots', $context, [
            'site_id' => $context->siteId,
            'check_id' => $context->checkId,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'created_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        // Transport failures can be accepted errored runs without any staged observation.
        SnapshotStaging::finalize('certificate_health_snapshots', $run, $claimToken, static function (\stdClass $row, string $endedAt): void {
            /** @var \stdClass&object{snapshot: string, site_id: int} $row */
            /** @var array{certificate_details: array<string, mixed>|null} $snapshot */
            $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $details = $snapshot['certificate_details'];
            if ($details !== null) {
                $details['additional_domains'] = json_encode($details['additional_domains'], JSON_THROW_ON_ERROR);
                unset($details['issuer_organization']);
                DB::table('detected_certificates')->upsert([
                    [...$details, 'site_id' => $row->site_id, 'created_at' => $endedAt, 'updated_at' => $endedAt],
                ], ['site_id', 'fingerprint'], ['issuer', 'domain', 'additional_domains', 'valid_from', 'valid_until', 'signature_algorithm', 'is_valid', 'updated_at']);
            }
        });
    }
}
