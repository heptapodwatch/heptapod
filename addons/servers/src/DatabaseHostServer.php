<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\HostServer;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseHostServer implements HostServer
{
    /** On for every install (it watches Heptapod itself); to follow the Servers switch, return InstanceFeature::Servers->enabled(). */
    public function monitored(): bool
    {
        return true;
    }

    public function openIssues(): array
    {
        $query = ServerIssue::query();
        $query->getQuery()->whereRaw('server_id = (SELECT id FROM servers WHERE own_host)')->whereNull('resolved_at')->orderBy('id');
        $issues = [];
        foreach ($query->get() as $issue) {
            $values = $issue->opened_values;
            $issues[] = ['kind' => $issue->kind->value, 'scope' => $issue->scope, 'details' => match ($issue->kind) {
                ServerIssueKind::NoReport => ['last_report_at' => $values['last_report_at'] ?? null, 'after_minutes' => $values['minutes'] ?? null],
                ServerIssueKind::DiskFull => ['mount' => $issue->scope, 'used_percent' => $values['value'] ?? null, 'threshold_percent' => $values['threshold'] ?? null,
                    'minutes' => $values['minutes'] ?? null],
                ServerIssueKind::MemoryLow => ['used_percent' => $values['value'] ?? null, 'threshold_percent' => $values['threshold'] ?? null,
                    'minutes' => $values['minutes'] ?? null],
                ServerIssueKind::LoadHigh => ['load' => $values['value'] ?? null, 'threshold_load' => $values['threshold'] ?? null, 'minutes' => $values['minutes'] ?? null],
            }];
        }

        return $issues;
    }

    public function filesystems(CarbonImmutable $now, int $freshMinutes): ?array
    {
        // The newest sample through the (server_id, observed_at) index.
        $latest = DB::selectOne("SELECT s.metrics->'filesystems' AS filesystems, coalesce(h.settings->'ignored_mounts', '[]') AS ignored
            FROM servers h JOIN LATERAL (SELECT metrics FROM server_samples WHERE server_id = h.id ORDER BY observed_at DESC LIMIT 1) s ON true
            WHERE h.own_host AND h.last_report_at >= ?", [$now->subMinutes($freshMinutes)->utc()->format('Y-m-d H:i:s.uP')]);
        if (! is_object($latest) || ! is_string($latest->filesystems ?? null) || ! is_string($latest->ignored ?? null)) {
            return null;
        }
        /** @var list<array{mount: string, total_bytes: int, free_bytes: int}> $filesystems */
        $filesystems = json_decode($latest->filesystems, true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $ignored */
        $ignored = json_decode($latest->ignored, true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_filter($filesystems, static fn (array $filesystem): bool => ! in_array($filesystem['mount'], $ignored, true)));
    }
}
