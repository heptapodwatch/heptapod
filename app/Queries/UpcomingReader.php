<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\UpcomingEventSource;
use Heptapod\Contracts\UpcomingOccurrence;
use Heptapod\Contracts\UpcomingPosition;
use Heptapod\Maintenance\MaintenanceOccurrences;
use Heptapod\Models\Check;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\RecurringMaintenancePeriod;
use Heptapod\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class UpcomingReader
{
    public function __construct(private SitesReader $sites, private MaintenanceOccurrences $occurrences, private MaintenanceReader $maintenance) {}

    /** @return iterable<array{CarbonImmutable, CarbonImmutable}> [start, end] of each occurrence that starts in the range */
    private function recurringDates(RecurringMaintenancePeriod $period, CarbonImmutable $now, CarbonImmutable $through): iterable
    {
        foreach (($this->occurrences)($period, $now->subDay()->format('Y-m-d'), $through->addDay()->format('Y-m-d')) as [$start, $end]) {
            if ($start->betweenIncluded($now, $through)) {
                yield [$start, $end];
            }
        }
    }

    /**
     * Cursor page merged from bounded source pages: each source returns its first limit+1 items after the cursor,
     * so the first `limit` items of the merge are exact and no source is truncated before sorting.
     *
     * @return array{items: list<array{at: CarbonImmutable, ends_at: CarbonImmutable|null, key: string, type: string, check_id: int|null, site_id: int|null, client_id: int|null, target_type: string|null, target_id: int|null, detail: string}>, has_more: bool}
     */
    public function page(User $user, CarbonImmutable $from, CarbonImmutable $until, ?int $clientId, ?string $onlyType, ?UpcomingPosition $after, int $limit): array
    {
        $candidates = [];
        $hasMore = false;
        if ($onlyType === null || $onlyType === 'maintenance') {
            $standalone = MaintenancePeriod::query();
            $this->maintenance->visibleTargets($standalone, $user, $clientId);
            $standalone->getQuery()->whereNull('recurring_maintenance_period_id')
                ->where('starts_at', '>=', $from->format('Y-m-d H:i:s.uP'))->where('starts_at', '<=', $until->format('Y-m-d H:i:s.uP'))
                ->when($after instanceof UpcomingPosition, static fn (Builder $query): Builder => $query->whereRaw(
                    '(starts_at, (\'maintenance:\' || id::text) COLLATE "C") > (?::timestamptz, ? COLLATE "C")', [$after?->at->format('Y-m-d H:i:s.uP'), $after?->key]))
                ->orderBy('starts_at')->orderByRaw('(\'maintenance:\' || id::text) COLLATE "C"')->limit($limit + 1);
            foreach ($standalone->get() as $period) {
                $candidates[] = $this->maintenanceOccurrence($period, $period->starts_at, $period->ends_at, 'maintenance:'.$period->id);
            }
            $recurring = RecurringMaintenancePeriod::query();
            $this->maintenance->visibleTargets($recurring, $user, $clientId);
            foreach ($recurring->lazyById(100) as $period) {
                // Expansion is bounded by the requested range; only the first limit+1 per series can reach the page.
                $taken = 0;
                foreach ($this->recurringDates($period, $from, $until) as [$start, $end]) {
                    $item = $this->maintenanceOccurrence($period, $start, $end, 'recurring:'.$period->id.':'.$start->timestamp);
                    if ($after instanceof UpcomingPosition && ! $after->before(new UpcomingOccurrence(0, $item['key'], $item['at'], 'maintenance', ''))) {
                        continue;
                    }
                    $candidates[] = $item;
                    if (++$taken > $limit) {
                        break;
                    }
                }
            }
        }
        if ($onlyType !== 'maintenance') {
            $sites = DB::table('sites')->whereIntegerInRaw('id', $this->sites->visibleSiteIds($user))->whereNull('paused_at')
                ->when($clientId !== null, static fn (Builder $query): Builder => $query->where('client_id', $clientId))->pluck('client_id', 'id');
            $checks = Check::active()->toBase()->whereIntegerInRaw('checks.site_id', $sites->keys()->all())->pluck('site_id', 'id');
            /** @var list<int> $checkIds */
            $checkIds = $checks->keys()->all();
            foreach (app()->tagged(UpcomingEventSource::class) as $source) {
                if (! $source instanceof UpcomingEventSource) {
                    throw new \LogicException('Upcoming source must implement its contract.');
                }
                $page = $source->page($checkIds, $from, $until, $after, $limit + 1);
                $participates = false;
                foreach ($page->occurrences as $occurrence) {
                    if ($onlyType !== null && $onlyType !== $occurrence->type) {
                        continue;
                    }
                    $participates = true;
                    $siteId = $checks[$occurrence->checkId] ?? throw new \LogicException('Upcoming occurrence must belong to a visible check.');
                    $candidates[] = ['at' => $occurrence->at->utc(), 'ends_at' => null, 'key' => $occurrence->key, 'type' => $occurrence->type, 'check_id' => $occurrence->checkId,
                        'site_id' => $this->integer($siteId), 'client_id' => $this->integer($sites[$siteId]), 'target_type' => null, 'target_id' => null, 'detail' => $occurrence->detail];
                }
                // Only a source that contributed to this type filter can continue it.
                $hasMore = $hasMore || ($page->hasMore && $participates);
            }
        }
        usort($candidates, static fn (array $a, array $b): int => [$a['at']->format('Y-m-d H:i:s.u'), $a['key']] <=> [$b['at']->format('Y-m-d H:i:s.u'), $b['key']]);

        return ['items' => array_slice($candidates, 0, $limit), 'has_more' => $hasMore || count($candidates) > $limit];
    }

    private function integer(mixed $value): int
    {
        return is_int($value) ? $value : throw new \LogicException('Expected an integer identifier.');
    }

    /** @return array{at: CarbonImmutable, ends_at: CarbonImmutable, key: string, type: string, check_id: null, site_id: int|null, client_id: int|null, target_type: string, target_id: int, detail: string} */
    private function maintenanceOccurrence(MaintenancePeriod|RecurringMaintenancePeriod $period, CarbonImmutable $start, CarbonImmutable $end, string $key): array
    {
        $targetId = $period->target_id;

        return ['at' => $start->utc(), 'ends_at' => $end->utc(), 'key' => $key, 'type' => 'maintenance', 'check_id' => null, 'site_id' => $period->target_type === 'site' ? $targetId : null,
            'client_id' => $period->target_type === 'client' ? $targetId : null, 'target_type' => $period->target_type, 'target_id' => $targetId, 'detail' => $period->name ?? $period->reason ?? ''];
    }
}
