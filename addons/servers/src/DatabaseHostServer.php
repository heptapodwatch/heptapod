<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Heptapod\Contracts\HostServer;

final readonly class DatabaseHostServer implements HostServer
{
    /** On for every install: it watches Heptapod itself. */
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
                ServerIssueKind::ServiceFailing => throw new \LogicException('The own host reports no services (EvaluateServerIssues).'),
            }];
        }

        return $issues;
    }
}
