<?php

declare(strict_types=1);

namespace Heptapod\Console\Commands;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\StoredValue;
use Heptapod\Models\SystemIssue;
use Heptapod\SystemHealth\EvaluateSystemIssues;
use Heptapod\SystemHealth\SystemIssueKind;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Open or resolve system issues (maintenance, backups, scheduler, mail) and mail Owners about changes')]
#[Signature('heptapod:evaluate-system-issues
    {--fallback : Run by the check engine while the scheduler is stale; does not count as the scheduler evaluation}')]
final class EvaluateSystemIssuesCommand extends Command
{
    public function handle(EvaluateSystemIssues $evaluate): int
    {
        $now = CarbonImmutable::now('UTC');
        if ($this->option('fallback') === true) {
            // A fallback success must not hide a failing scheduled evaluation (scheduler_stale reads the command's own record),
            // and a running evaluation already does the work.
            if (! $evaluate($now, skipWhileRunning: true)) {
                $this->line('Another system issue evaluation is running; skipped.');

                return self::SUCCESS;
            }
        } else {
            $evaluate($now);
            $evaluate->recordCommandEvaluation($now);
        }
        foreach (SystemIssue::open()->get() as $issue) {
            $this->line($issue->kind->value.' open since '.$issue->opened_at->toIso8601String());
        }
        // The model hides kinds only a newer release knows; say once a day that such issues are open.
        $hidden = SystemIssue::query()->withoutGlobalScope('known_kind')->getQuery()->whereNull('resolved_at')
            ->whereNotIn('kind', array_column(SystemIssueKind::cases(), 'value'))->pluck('kind');
        foreach ($hidden as $kind) {
            StoredValue::unknown('system_issues.kind', is_string($kind) ? $kind : '');
        }

        return self::SUCCESS;
    }
}
