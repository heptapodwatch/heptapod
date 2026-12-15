<?php

declare(strict_types=1);

namespace Heptapod\Addons\Cron;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CronPingUrl;
use Heptapod\Contracts\HistoryPrune;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\RunPersistence;
use Illuminate\Support\Facades\DB;

final readonly class CronPersistence implements RunPersistence
{
    public function __construct(private CronPingUrl $pingUrl, private ListPaging $paging) {}

    public function tasksDetail(int $checkId, bool $canViewCapabilities): CronTasksDetailData
    {
        $query = CronCheck::query()->where('check_id', $checkId);
        $query->getQuery()->orderBy('id');
        $page = $this->paging->paginate($query, 'cron_tasks');
        /** @var list<CronCheck> $visible */
        $visible = $page->items();
        $ids = array_map(static fn (CronCheck $task): int => $task->id, $visible);
        $results = DB::table('cron_run_tasks')->where('check_id', $checkId)->whereIn('cron_check_id', $ids)
            ->where('run_ended_at', '>=', CarbonImmutable::now('UTC')->subDays(30)->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('run_ended_at')->orderByDesc('run_id')->orderByDesc('cron_check_id')->limit(1001)->get(['cron_check_id', 'result', 'run_ended_at']);
        $days = [];
        foreach ($results->take(1000) as $row) {
            /** @var \stdClass&object{cron_check_id: int, result: string, run_ended_at: string} $row */
            $day = CarbonImmutable::parse($row->run_ended_at)->utc()->toDateString();
            $days[$row->cron_check_id][$day] ??= ['day' => $day, 'result' => $row->result];
        }
        $rows = [];
        foreach ($visible as $task) {
            $duration = $task->latest_result === CronTaskResult::Finished && is_numeric($task->ping_meta['runtime'] ?? null)
                ? (float) $task->ping_meta['runtime'] : null;
            $rows[] = [
                'id' => $task->id, 'name' => $task->name, 'result' => $task->aggregate_result->value,
                'type' => $task->type, 'cron_expression' => $task->cron_expression, 'timezone' => $task->server_timezone,
                'frequency_minutes' => $task->frequency_in_minutes, 'grace_minutes' => $task->graceMinutes(),
                'last_ping_at' => $task->latest_ping_at?->toIso8601String(), 'last_duration_seconds' => $duration,
                'next_due_at' => $task->next_due_at->toIso8601String(),
                'ping_url' => $canViewCapabilities ? $this->pingUrl->for($task->uuid) : '********',
                'days' => array_values($days[$task->id] ?? []),
            ];
        }

        return new CronTasksDetailData($rows, PaginationData::fromPaginator($page), $results->count() > 1000);
    }

    public function purgeCheck(int $checkId, int $limit): int
    {
        // The tasks themselves are configuration and go with the final cascade.
        $statements = [
            'DELETE FROM cron_pings WHERE ctid = ANY(ARRAY(SELECT ctid FROM cron_pings
                WHERE cron_check_id IN (SELECT id FROM cron_checks WHERE check_id = ?) LIMIT ?))',
            'DELETE FROM cron_run_tasks WHERE ctid = ANY(ARRAY(SELECT ctid
                FROM cron_run_tasks WHERE check_id = ? AND run_ended_at IS NOT NULL LIMIT ?))',
        ];
        foreach ($statements as $statement) {
            $deleted = DB::delete($statement, [$checkId, $limit]);
            if ($deleted > 0) {
                return $deleted;
            }
        }

        return 0;
    }

    public function prunedTables(): array
    {
        return ['cron_run_tasks', 'cron_pings'];
    }

    public function historyPrunes(): array
    {
        return [new HistoryPrune('cron_run_tasks', idColumn: 'run_id', baselinePer: 'cron_check_id'), new HistoryPrune('cron_pings', 'received_at')];
    }

    public function discard(int $runId, string $claimToken): void
    {
        DB::table('cron_run_tasks')->where('run_id', $runId)->where('claim_token', $claimToken)->whereNull('run_ended_at')->delete();
    }
}
