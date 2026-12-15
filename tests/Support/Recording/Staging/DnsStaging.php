<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Dns\DnsCheck;
use Heptapod\Addons\Dns\DnsPersistence;
use Heptapod\Addons\Dns\DnsSnapshot;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** What the engine stages and accepts for DnsPersistence's tables in production (engine/crates/checks/src/dns/persistence.rs), for tests and the review seeders. */
final readonly class DnsStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'snapshot' || count($rows) !== 1) {
            throw new \InvalidArgumentException('DNS persistence requires one snapshot row.');
        }
        $data = Validator::make($rows[0], [
            'dns_records' => ['present', 'array', 'list', 'max:'.DnsCheck::MaxTotalRecords],
            'raw_dns_records' => ['present', 'array:'.implode(',', DnsCheck::Types)],
            'raw_dns_records.*' => ['array', 'list', 'max:'.DnsCheck::MaxTotalRecords],
            'raw_dns_records.*.*' => ['string', 'max:65535'],
            'normalized_records' => ['present', 'array', 'max:154'],
            'normalized_records.*' => ['array', 'list', 'max:1000'],
            'issues' => ['present', 'array', 'list', 'max:200'],
            'issues.*' => ['array:type,host,record_type,nameserver,reason'],
            'issues.*.type' => ['required', 'in:dns.issue.records_missing,dns.issue.resolves_to_nothing,dns.issue.nameservers_missing,dns.issue.nameservers_out_of_sync,dns.issue.nameserver_unreachable,dns.issue.nameservers_unreachable'],
            'issues.*.host' => ['required', 'string', 'max:253'],
            'issues.*.record_type' => ['present', 'nullable', 'in:'.implode(',', DnsCheck::Types)],
            'issues.*.nameserver' => ['sometimes', 'required', 'string', 'max:253'],
            'issues.*.reason' => ['sometimes', 'required', 'in:timeout,servfail,private_target'],
            'authoritative_nameservers' => ['present', 'array', 'list', 'max:'.(DnsCheck::MaxNameserversPerTarget * 22)],
            'authoritative_nameservers.*' => ['required', 'string', 'max:253'],
            'baseline_generation' => ['required', 'integer:strict', 'min:0'],
            'auto_accept_changes' => ['sometimes', 'boolean:strict'],
            'expected' => ['present', 'array', 'list', 'max:154'],
            'expected.*' => ['required', 'string', 'distinct'],
        ])->validate();
        /** @var list<array<string, mixed>> $records */
        $records = $data['dns_records'];
        // The external seam may supply malformed records; validate before storing any dataset.
        foreach (array_chunk($records, 1000) as $batch) {
            DnsSnapshot::normalize($batch);
        }
        $expected = $data['expected'];
        $generation = $data['baseline_generation'];
        $autoAccept = $data['auto_accept_changes'] ?? false;
        unset($data['expected'], $data['baseline_generation'], $data['auto_accept_changes']);
        DB::transaction(function () use ($context, $data, $expected, $generation, $autoAccept): void {
            $existing = DB::table('dns_observations')->where('run_id', $context->runId)->where('claim_token', $context->claimToken)->lockForUpdate()->first();
            if ($existing !== null && $existing->run_ended_at !== null) {
                throw new \LogicException('Cannot stage an accepted DNS observation.');
            }
            DB::table('dns_observations')->updateOrInsert(['run_id' => $context->runId, 'claim_token' => $context->claimToken], [
                'site_id' => $context->siteId, 'check_id' => $context->checkId,
                'snapshot' => json_encode($data, JSON_THROW_ON_ERROR), 'expected' => json_encode($expected, JSON_THROW_ON_ERROR),
                'baseline_generation' => $generation, 'auto_accept_changes' => $autoAccept,
                'created_at' => now()->format('Y-m-d H:i:s.uP'),
            ]);
        });
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        DB::transaction(function () use ($run, $claimToken): void {
            $query = DB::table('dns_observations')->where('run_id', $run->id)->where('claim_token', $claimToken);
            $row = $query->lockForUpdate()->first();
            // Resolver failures have no staged DNS observation; acceptance must preserve the baseline.
            if ($row === null) {
                return;
            }
            /** @var \stdClass&object{check_id: int, site_id: int, snapshot: string, expected: string, baseline_generation: int, auto_accept_changes: bool, run_ended_at: string|null} $row */
            if ($row->run_ended_at !== null) {
                if (! CarbonImmutable::parse($row->run_ended_at)->eq($run->endedAt)) {
                    throw new \LogicException('DNS attempt already accepted for a different timestamp.');
                }

                return;
            }
            $state = app(DnsPersistence::class)->baselineState($row->check_id);
            $ended = $run->endedAt->format('Y-m-d H:i:s.uP');
            $query->update(['run_ended_at' => $ended]);
            // Reset invalidates pre-reset comparison state, not the recorder's evaluation-time outcome.
            if ($row->baseline_generation !== $state['generation']) {
                return;
            }
            /** @var array{dns_records: list<array<string, int|string>>, raw_dns_records: array<string, list<string>>, normalized_records: array<string, list<array<string, int|string>>>, issues: list<array{type: string, host: string, record_type: string|null}>, authoritative_nameservers: list<string>} $data */
            $data = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $snapshot = new DnsSnapshot(...$data);
            $previous = $state['baseline'] === null ? null : DB::table('dns_observations')->where('check_id', $row->check_id)
                ->where('run_id', '<>', $run->id)->whereNotNull('run_ended_at')
                ->orderByDesc('run_ended_at')->orderByDesc('run_id')->first(['snapshot']);
            /** @var (\stdClass&object{snapshot: string})|null $previous */
            /** @var array{normalized_records: array<string, list<array<string, int|string>>>, issues: list<array<string, mixed>>, authoritative_nameservers: list<string>}|null $previousSnapshot */
            $previousSnapshot = $previous === null ? ($state['baseline']['snapshot'] ?? null) : json_decode($previous->snapshot, true, flags: JSON_THROW_ON_ERROR);
            // History records the actual address deltas, even when proxy rotation is equivalent for alerts.
            $diff = $previousSnapshot === null ? [] : $snapshot->changes($previousSnapshot['normalized_records'], ignoreProxyRotation: false);
            $changed = $previousSnapshot === null || DnsSnapshot::comparisonIdentity($data['normalized_records']) !== DnsSnapshot::comparisonIdentity($previousSnapshot['normalized_records']) || DnsSnapshot::comparisonIdentity($data['issues']) !== DnsSnapshot::comparisonIdentity($previousSnapshot['issues']) || $data['authoritative_nameservers'] !== $previousSnapshot['authoritative_nameservers'];
            if ($state['baseline'] === null || $row->auto_accept_changes) {
                DB::table('dns_baselines')->updateOrInsert(['check_id' => $row->check_id], [
                    'run_id' => $run->id, 'snapshot' => $row->snapshot, 'expected' => $row->expected,
                    'accepted_by' => null, 'accepted_by_name' => null, 'accepted_at' => null, 'accepted_pending_recheck' => false,
                    'warning_episode_run_id' => null,
                ]);
            } else {
                $acceptedChanges = $snapshot->changes($state['baseline']['snapshot']['normalized_records']);
                $marker = $state['warning_episode_run_id'];
                DB::table('dns_baselines')->where('check_id', $row->check_id)->update([
                    'accepted_pending_recheck' => false,
                    'warning_episode_run_id' => $acceptedChanges !== [] ? ($marker ?? $run->id) : ($data['issues'] === [] ? null : $marker),
                ]);
            }
            if ($changed) {
                DB::table('dns_history_items')->insert([
                    ...array_map(static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR), $data),
                    'check_id' => $row->check_id, 'site_id' => $row->site_id, 'run_id' => $run->id, 'run_ended_at' => $ended,
                    'initial' => $state['baseline'] === null && $previous === null, 'diff' => json_encode($diff, JSON_THROW_ON_ERROR),
                    'diff_summary' => implode(', ', array_map(static fn (string $type, array $change): string => $type.': +'.count($change['added']).' −'.count($change['removed']), array_keys($diff), array_values($diff))), 'created_at' => $ended,
                    'raw_dns_records' => json_encode((object) $data['raw_dns_records'], JSON_THROW_ON_ERROR),
                ]);
            }
        });
    }
}
