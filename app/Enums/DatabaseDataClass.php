<?php

declare(strict_types=1);

namespace Heptapod\Enums;

use Heptapod\Checks\History\RetentionPolicy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A group of tables that grows by one intake and is trimmed by one retention setting; Other is the rest of the database. */
#[TypeScript]
enum DatabaseDataClass: string
{
    case CheckResults = 'check_results';
    case Attempts = 'attempts';
    case HourlyRollups = 'hourly_rollups';
    case DailyRollups = 'daily_rollups';
    case History = 'history';
    case Other = 'other';

    /** @return list<string> Core tables; check results add the tables of every addon's RunPersistence::prunedTables(). */
    public function coreTables(): array
    {
        return match ($this) {
            self::CheckResults => ['check_runs'],
            self::Attempts => ['check_run_attempts'],
            self::HourlyRollups => ['check_run_rollups_hourly'],
            self::DailyRollups => ['check_run_rollups_daily'],
            self::History => ['events', 'deliveries', 'incidents', 'deploys', 'activity_log'],
            self::Other => [],
        };
    }

    /**
     * The table and indexed timestamp whose rows in one day are the daily intake. Rollups name their bucket unit: their
     * window ends at the current bucket's start, so it holds complete buckets only and never the one still filling.
     *
     * @return array{0: string, 1: string, 2: 'hour'|'day'|null}|null
     */
    public function intakeColumn(): ?array
    {
        return match ($this) {
            self::CheckResults => ['check_runs', 'ended_at', null],
            self::Attempts => ['check_run_attempts', 'requested_at', null],
            self::HourlyRollups => ['check_run_rollups_hourly', 'bucket_start', 'hour'],
            self::DailyRollups => ['check_run_rollups_daily', 'bucket_start', 'day'],
            self::History => ['events', 'occurred_at', null],
            self::Other => null,
        };
    }

    public function retentionVariable(): ?string
    {
        return match ($this) {
            self::CheckResults => 'MONITORING_RAW_RETENTION_DAYS',
            self::Attempts => 'MONITORING_ATTEMPT_RETENTION_DAYS',
            self::HourlyRollups => 'MONITORING_HOURLY_ROLLUP_RETENTION_DAYS',
            self::DailyRollups => 'MONITORING_DAILY_ROLLUP_RETENTION_DAYS',
            self::History => 'MONITORING_HISTORY_RETENTION_DAYS',
            self::Other => null,
        };
    }

    public function configuredDays(RetentionPolicy $policy): ?int
    {
        return match ($this) {
            self::CheckResults => $policy->rawDays,
            self::Attempts => $policy->attemptDays,
            self::HourlyRollups => $policy->hourlyDays,
            self::DailyRollups => $policy->dailyDays,
            self::History => $policy->historyDays,
            self::Other => null,
        };
    }

    /**
     * The longest a row stays when maintenance actually deletes this class, or null when nothing deletes it yet.
     *
     * @param  bool  $monthlyRunPartitions  whether a monthly check_runs partition of an earlier release is still retained
     */
    public function enforcedDays(RetentionPolicy $policy, bool $monthlyRunPartitions): ?int
    {
        return match ($this) {
            // Raw results leave with their whole partition: a day, or a month while monthly ones of earlier releases remain.
            self::CheckResults => $policy->rawDays + ($monthlyRunPartitions ? 31 : 1),
            self::Attempts => $policy->attemptDays,
            self::HourlyRollups => $policy->hourlyDeletionEnabled ? $policy->hourlyDays : null,
            self::DailyRollups, self::History, self::Other => null,
        };
    }
}
