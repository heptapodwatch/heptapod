<?php

declare(strict_types=1);

namespace Heptapod\Addons\CertificateHealth;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\HistoryPrune;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\StagedSnapshots;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CertificatePersistence implements RunPersistence
{
    public function timeline(int $checkId): CertificateTimelineData
    {
        $rows = DB::table('certificate_health_snapshots')->where('check_id', $checkId)->whereNotNull('run_ended_at')
            ->orderByDesc('run_ended_at')->orderByDesc('run_id')->limit(21)->get(['run_id', 'run_ended_at', 'snapshot']);
        $observations = [];
        foreach ($rows as $row) {
            /** @var \stdClass&object{run_id: int, run_ended_at: string, snapshot: string} $row */
            /** @var array{certificate_details: array{fingerprint: string, issuer: string, valid_from: string, valid_until: string, domain: string, additional_domains: list<string>}|null} $snapshot */
            $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $certificate = $snapshot['certificate_details'];
            $observations[] = [
                'run_id' => $row->run_id, 'observed_at' => CarbonImmutable::parse($row->run_ended_at)->utc()->toIso8601String(),
                'fingerprint' => $certificate['fingerprint'] ?? null,
                'issuer' => $certificate['issuer'] ?? null,
                'valid_from' => isset($certificate['valid_from']) ? CarbonImmutable::parse($certificate['valid_from'])->utc()->toIso8601String() : null,
                'valid_until' => isset($certificate['valid_until']) ? CarbonImmutable::parse($certificate['valid_until'])->utc()->toIso8601String() : null,
                'names' => $certificate === null ? [] : array_values(array_unique(array_filter([$certificate['domain'], ...$certificate['additional_domains']], static fn (string $name): bool => $name !== ''))),
                'changed' => null,
            ];
        }
        foreach ($observations as $index => &$observation) {
            $previous = $observations[$index + 1] ?? null;
            if ($previous !== null) {
                $observation['changed'] = $observation['fingerprint'] !== $previous['fingerprint']
                    || $observation['issuer'] !== $previous['issuer']
                    || $observation['valid_from'] !== $previous['valid_from']
                    || $observation['valid_until'] !== $previous['valid_until'];
            }
        }
        unset($observation);

        $groups = [];
        foreach (array_slice($observations, 0, 20) as $observation) {
            $last = array_key_last($groups);
            if ($last !== null && $observation['changed'] === false && $groups[$last]['changed'] === false
                && $observation['fingerprint'] === $groups[$last]['fingerprint']
                && $observation['issuer'] === $groups[$last]['issuer']
                && $observation['valid_from'] === $groups[$last]['valid_from']
                && $observation['valid_until'] === $groups[$last]['valid_until']) {
                $groups[$last]['count']++;
                $groups[$last]['first_observed_at'] = $observation['observed_at'];
            } else {
                $groups[] = [...$observation, 'count' => 1, 'first_observed_at' => $observation['observed_at']];
            }
        }

        return new CertificateTimelineData($groups);
    }

    public function purgeCheck(int $checkId, int $limit): int
    {
        return StagedSnapshots::purge('certificate_health_snapshots', $checkId, $limit);
    }

    public function prunedTables(): array
    {
        return ['certificate_health_snapshots'];
    }

    public function historyPrunes(): array
    {
        // Preserve the certificate-bearing baseline even after errors or a long pause.
        return [new HistoryPrune('certificate_health_snapshots', baselinePer: 'check_id',
            baselineFilters: [static fn (Builder $accepted): Builder => $accepted->whereNotNull('snapshot->certificate_details->fingerprint')])];
    }

    public function discard(int $runId, string $claimToken): void
    {
        StagedSnapshots::discard('certificate_health_snapshots', $runId, $claimToken);
    }
}
