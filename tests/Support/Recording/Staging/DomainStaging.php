<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\Validator;

/** What the engine stages and accepts for DomainPersistence's tables in production (engine/crates/checks/src/domain/persistence.rs), for tests and the review seeders. */
final readonly class DomainStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'snapshot' || count($rows) !== 1) {
            throw new \InvalidArgumentException('Domain persistence requires one snapshot row.');
        }
        $snapshot = Validator::make($rows[0], [
            'domain' => ['required', 'string', 'max:253'],
            'registrar' => ['present', 'nullable', 'string', 'max:1000'],
            'expires_at' => ['present', 'nullable', 'date'],
            'registered_at' => ['present', 'nullable', 'date'],
            'last_changed_at' => ['present', 'nullable', 'date'],
            'last_updated_in_rdap_db_at' => ['present', 'nullable', 'date'],
            'created_at' => ['required', 'date'],
            'nameservers' => ['present', 'array', 'list', 'max:100'],
            'nameservers.*' => ['string', 'max:253'],
            'domain_statuses' => ['present', 'array', 'max:100'],
            'domain_statuses.*' => ['boolean:strict'],
            'rdap_domain_response' => ['present', 'nullable', 'array'],
            // A private-suffix row records that no registry was asked.
            'date_precision' => ['required_unless:not_supported_reason,private_suffix', 'nullable', 'in:exact,day'],
            'source' => ['required_unless:not_supported_reason,private_suffix', 'nullable', 'in:rdap,whois'],
            'server' => ['required_unless:not_supported_reason,private_suffix', 'nullable', 'string', 'max:2000'],
            'not_supported_reason' => ['present', 'nullable', 'in:registry_does_not_publish,lookup_unavailable,private_suffix'],
        ])->validate();
        $snapshot['domain_statuses'] = (object) $snapshot['domain_statuses'];
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        if (strlen($json) > 270336) {
            throw new \InvalidArgumentException('Domain snapshot exceeds its storage bound.');
        }
        SnapshotStaging::stage('domain_snapshots', $context, [
            'site_id' => $context->siteId, 'check_id' => $context->checkId,
            'snapshot' => $json, 'created_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        // Lookup errors have no staged observation and must not replace the baseline.
        SnapshotStaging::finalize('domain_snapshots', $run, $claimToken);
    }
}
