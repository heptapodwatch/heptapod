<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunRollupDaily;
use Heptapod\Models\CheckRunRollupHourly;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/NotificationChannels.php';

pest()->use(DatabaseTruncation::class);

beforeAll(function (): void {
    RefreshDatabaseState::$migrated = false;
});

afterEach(function (): void {
    // Forward-only upgrade migrations cannot roll back. Drop this test schema, then let the next test rebuild it.
    $this->artisan('db:wipe', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
    expect(DB::getSchemaBuilder()->getTables())->toBe([]);
    RefreshDatabaseState::$migrated = false;
});

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
    expect(DB::transactionLevel())->toBe(0)
        ->and(Check::query()->count())->toBe(0)
        ->and(Event::query()->count())->toBe(0)
        ->and(Delivery::query()->count())->toBe(0);
});

/** @return array{check: Check, run: CheckRun, incident: Incident, snapshot: int, finding: string} */
function legacyLinkUpgrade(bool $stillBroken = false): array
{
    $check = Check::factory()->create(['type' => CheckKey::BrokenLinks, 'latest_run_result' => CheckResult::Warning]);
    $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Warning, 'summary' => 'broken_links.warning',
        'metrics' => ['broken_internal' => 0, 'broken_external' => $stillBroken ? 2 : 1], 'evidence' => ['crawl_truncated' => false, 'comparison_limit_reached' => false]]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);
    $incident = Incident::factory()->for($check)->create();
    $url = 'https://external.example.test/refused';
    $finding = hash('sha256', $url);
    $ids = $stillBroken ? [$finding, hash('sha256', 'https://external.example.test/missing')] : [$finding];
    $snapshot = DB::table('crawl_snapshots')->insertGetId(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $run->id,
        'claim_token' => '00000000-0000-4000-8000-000000000001', 'run_ended_at' => $run->ended_at, 'collected_at' => now(),
        'settings' => '{}', 'truncated' => false, 'observed_urls' => '[]', 'observed_pages' => '[]', 'discovered_urls' => '[]',
        'discovery_complete' => true, 'evaluated_finding_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
        'site_url' => $check->site->url, 'target_fingerprint' => str_repeat('a', 64), 'classification_policy_version' => null]);
    DB::table('crawl_findings')->insert(['snapshot_id' => $snapshot, 'crawled_url' => $url, 'relative_crawled_url' => $url,
        'status_code' => 403, 'type' => 'link', 'error_message' => 'request_failed', 'internal' => false]);
    if ($stillBroken) {
        DB::table('crawl_findings')->insert(['snapshot_id' => $snapshot, 'crawled_url' => 'https://external.example.test/missing', 'relative_crawled_url' => '/missing',
            'status_code' => 404, 'type' => 'link', 'error_message' => 'request_failed', 'internal' => false]);
    }

    return ['check' => $check, 'run' => $run, 'incident' => $incident, 'snapshot' => $snapshot, 'finding' => $finding];
}

/** @param array{check: Check, run: CheckRun, incident: Incident, snapshot: int, finding: string} $legacy */
function legacyLinkAlert(array $legacy, array $payload = [], string $type = 'broken_links.new_broken_found', bool $routed = false): Event
{
    return Event::factory()->for($legacy['check'])->for($legacy['incident'])->create(['type' => $type, 'to_result' => CheckResult::Warning,
        'notification_routed_at' => $routed ? now() : null,
        'payload' => ['run_id' => $legacy['run']->id, 'finding_ids' => [$legacy['finding']], 'truncated' => false, ...$payload]]);
}

function legacyLinkDelivery(Event $event, string $state = 'pending'): Delivery
{
    return Delivery::query()->create(['event_id' => $event->id, 'destination_id' => NotificationDestination::factory()->create()->id,
        'state' => $state, 'next_attempt_at' => now(), 'suppression_evaluated_at' => now(),
        // Production leases use PostgreSQL's clock. Fixed distant dates make live/expired states independent of the host date.
        'lease_until' => $state === 'sending' ? '2100-01-01T00:00:00Z' : null, 'sent_at' => $state === 'sent' ? now() : null]);
}

/** @return array<string, list<array<string, mixed>>> */
function linkUpgradeSnapshot(): array
{
    $snapshot = [];
    foreach (['checks', 'check_runs', 'incidents', 'crawl_snapshots', 'crawl_findings', 'events', 'deliveries'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    return $snapshot;
}

it('previews the production upgrade command without writes and blocks live sending leases before any reclassification', function (): void {
    $legacy = legacyLinkUpgrade();
    $delivery = legacyLinkDelivery(legacyLinkAlert($legacy), 'sending');
    $before = linkUpgradeSnapshot();

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--dry-run' => true, '--no-interaction' => true])->assertFailed();
    expect(linkUpgradeSnapshot())->toBe($before);
    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertFailed();
    expect(linkUpgradeSnapshot())->toBe($before);
    $delivery->update(['lease_until' => '2000-01-01T00:00:00Z']);
    $before = linkUpgradeSnapshot();

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--dry-run' => true, '--no-interaction' => true])->assertSuccessful();

    expect(linkUpgradeSnapshot())->toBe($before);
});

it('relabels legacy findings silently and suppresses only fully explained unsent alerts without resolving incidents', function (): void {
    $legacy = legacyLinkUpgrade();
    $obsolete = legacyLinkAlert($legacy);
    $warning = legacyLinkAlert($legacy, type: 'check.result_changed');
    $pending = legacyLinkDelivery($obsolete);
    $failed = legacyLinkDelivery($obsolete, 'failed');
    $expired = legacyLinkDelivery($obsolete, 'sending');
    $expired->update(['lease_until' => '2000-01-01T00:00:00Z']);
    $sentEvent = legacyLinkAlert($legacy, routed: true);
    $sent = legacyLinkDelivery($sentEvent, 'sent');
    $truncated = legacyLinkAlert($legacy, ['truncated' => true]);
    $foreignFinding = legacyLinkAlert($legacy, ['finding_ids' => ['unexplained-finding']]);
    $unknownRun = legacyLinkAlert($legacy, ['run_id' => 999999]);
    $mixed = legacyLinkUpgrade(stillBroken: true);
    $mixedWarning = legacyLinkAlert($mixed, type: 'check.result_changed');
    $mixedAlert = legacyLinkAlert($mixed, ['finding_ids' => [$mixed['finding'], hash('sha256', 'https://external.example.test/missing')]]);
    $incidentBefore = $legacy['incident']->refresh()->getAttributes();
    $sentBefore = $sent->refresh()->getAttributes();

    // This is the same entry point and policy argument docker/prod/entrypoint.sh runs before workers start.
    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();

    expect(DB::table('crawl_snapshots')->where('id', $legacy['snapshot'])->value('classification_policy_version'))->toBe(2)
        ->and(DB::table('crawl_findings')->where('snapshot_id', $legacy['snapshot'])->value('error_message'))->toBe('access_refused')
        ->and($legacy['check']->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and($legacy['run']->refresh()->result)->toBe(RunResult::Succeeded)
        ->and($legacy['run']->evidence['not_verifiable_reasons'])->toBe(['access_refused' => 1])
        ->and($mixed['check']->refresh()->latest_run_result)->toBe(CheckResult::Warning)
        ->and($legacy['incident']->refresh()->getAttributes())->toBe($incidentBefore)
        ->and($sent->refresh()->getAttributes())->toBe($sentBefore);
    foreach ([$obsolete, $warning] as $event) {
        expect($event->refresh()->suppressed)->toBeTrue()->and($event->suppression_reason)->toBe('policy_reclassified');
    }
    foreach ([$pending, $failed, $expired] as $delivery) {
        expect($delivery->refresh()->suppressed)->toBeTrue()->and($delivery->suppression_reason)->toBe('policy_reclassified');
    }
    foreach ([$sentEvent, $truncated, $foreignFinding, $unknownRun, $mixedWarning, $mixedAlert] as $event) {
        expect($event->refresh()->suppressed)->toBeFalse();
    }
    expect(Event::query()->where('type', 'check.findings_reclassified')->count())->toBe(2)
        ->and(Event::query()->whereIn('type', ['incident.resolved', 'incident.opened'])->count())->toBe(0)
        ->and($mixed['incident']->refresh()->resolved_at)->toBeNull();
    $after = linkUpgradeSnapshot();

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();

    expect(linkUpgradeSnapshot())->toBe($after);
});

it('starts version 1 DNS and TLS handshake failures where their retained history does and schedules the next evaluation at once for the persistent ones', function (): void {
    $gone = 'https://gone.example.test/';
    $flaky = 'https://flaky.example.test/';
    // Failures of one check, oldest snapshot first; the flaky host answered on the second day.
    $history = [[$gone => 'dns_unresolved', $flaky => 'tls_handshake_failed'], [$gone => 'dns_unresolved'], [$gone => 'dns_unresolved', $flaky => 'tls_handshake_failed'], [$gone => 'dns_unresolved', $flaky => 'tls_handshake_failed']];
    $seed = function (array $history): array {
        $check = Check::factory()->create(['type' => CheckKey::BrokenLinks, 'latest_run_result' => CheckResult::Succeeded, 'next_run_at' => now()->addHours(20)]);
        $run = CheckRun::factory()->for($check)->create(['started_at' => now(), 'ended_at' => now(), 'result' => RunResult::Succeeded, 'summary' => 'broken_links.succeeded', 'metrics' => ['broken_internal' => 0, 'broken_external' => 0], 'evidence' => ['crawl_truncated' => false]]);
        $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);
        $snapshot = null;
        foreach ($history as $index => $failures) {
            $at = now()->subDays(count($history) - 1 - $index);
            $snapshot = DB::table('crawl_snapshots')->insertGetId(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $index === count($history) - 1 ? $run->id : 1_000_000 + $index,
                'claim_token' => Str::uuid()->toString(), 'run_ended_at' => $index === count($history) - 1 ? $run->ended_at : $at, 'collected_at' => $at,
                'settings' => '{}', 'truncated' => false, 'observed_urls' => '[]', 'observed_pages' => '[]', 'discovered_urls' => '[]', 'discovery_complete' => true,
                'evaluated_finding_ids' => '[]', 'site_url' => $check->site->url, 'target_fingerprint' => str_repeat('a', 64), 'classification_policy_version' => 1]);
            foreach ($failures as $url => $label) {
                DB::table('crawl_findings')->insert(['snapshot_id' => $snapshot, 'crawled_url' => $url, 'relative_crawled_url' => $url, 'type' => 'link', 'error_message' => $label, 'internal' => false]);
            }
        }

        return [$check, $snapshot];
    };
    [$check, $snapshot] = $seed($history);
    [$young, $youngSnapshot] = $seed(array_slice($history, 2));
    $failingSince = fn (int $snapshot, string $url): ?string => DB::table('crawl_findings')->where('snapshot_id', $snapshot)->where('crawled_url', $url)->value('failing_since');

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();

    expect(DB::table('crawl_snapshots')->whereIn('id', [$snapshot, $youngSnapshot])->pluck('classification_policy_version')->all())->toBe([2, 2])
        ->and($failingSince($snapshot, $gone))->toBe('2026-10-02 12:00:00+00')
        ->and($failingSince($snapshot, $flaky))->toBe('2026-10-04 12:00:00+00')
        ->and($failingSince($youngSnapshot, $gone))->toBe('2026-10-04 12:00:00+00')
        ->and(DB::table('crawl_findings')->where('snapshot_id', $snapshot)->orderBy('crawled_url')->pluck('error_message')->all())->toBe(['tls_handshake_failed', 'dns_unresolved'])
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and($check->next_run_at->equalTo(now()))->toBeTrue()
        ->and($young->refresh()->next_run_at->equalTo(now()->addHours(20)))->toBeTrue()
        ->and(Event::query()->count())->toBe(0);
});

it('strips terminal escape sequences and control characters from site names in output', function (): void {
    $legacy = legacyLinkUpgrade();
    $legacy['check']->site->update(['friendly_name' => "Shop\x1b[31m\x1b]0;title\x07\r\nFakeRow"]);

    expect(Artisan::call('heptapod:reclassify-links', ['--policy' => '2', '--dry-run' => true, '--no-interaction' => true]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('Shop FakeRow')
        ->and($output)->not->toContain("\x1b", "\x07", "\r")
        ->and($output)->not->toMatch('/\nFakeRow/');
});

it('strips terminal escape sequences and control characters from channel labels in notification migration preview output', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    restoreRoutingSchema();
    $team = DB::table('notification_destinations')->insertGetId([
        'label' => "Alerts\x1b[31m\x1b]0;title\x07\r\nForged",
        'channel' => 'mail',
        'locale' => 'en',
        'enabled' => true,
        'config' => json_encode(['email' => 'team@example.test'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $ruleA = DB::table('notification_rules')->insertGetId(['event_type' => 'check.warning', 'scope_type' => 'site', 'scope_id' => $siteA->id, 'created_at' => now(), 'updated_at' => now()]);
    $ruleB = DB::table('notification_rules')->insertGetId(['event_type' => 'check.warning', 'scope_type' => 'site', 'scope_id' => $siteB->id, 'digest' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('notification_rule_destination')->insert([
        ['notification_rule_id' => $ruleA, 'notification_destination_id' => $team],
        ['notification_rule_id' => $ruleB, 'notification_destination_id' => $team],
    ]);

    expect(Artisan::call('heptapod:notifications:migration-preview', ['--no-interaction' => true]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('Alerts Forged')
        ->and($output)->not->toContain("\x1b", "\x07", "\r")
        ->and($output)->not->toMatch('/\nForged/');
});

it('rejects an unsupported upgrade policy without changing stored data', function (): void {
    legacyLinkUpgrade();
    $before = linkUpgradeSnapshot();

    $this->artisan('heptapod:reclassify-links', ['--policy' => '999', '--no-interaction' => true])->assertFailed();

    expect(linkUpgradeSnapshot())->toBe($before);
});

it('streams reclassification one check at a time without loading every snapshot before the first update', function (): void {
    $first = legacyLinkUpgrade();
    $second = legacyLinkUpgrade();
    $milestones = [];
    DB::listen(static function (QueryExecuted $query) use (&$milestones, $first, $second): void {
        if (str_contains($query->sql, 'from "crawl_findings"') && ($query->bindings[0] ?? null) === $first['snapshot']) {
            $milestones[] = 'read:first';
        } elseif (str_contains($query->sql, 'from "crawl_findings"') && ($query->bindings[0] ?? null) === $second['snapshot']) {
            $milestones[] = 'read:second';
        } elseif (str_starts_with(strtolower($query->sql), 'update "crawl_snapshots"') && ($query->bindings[count($query->bindings) - 1] ?? null) === $first['snapshot']) {
            $milestones[] = 'update:first';
        } elseif (str_starts_with(strtolower($query->sql), 'update "crawl_snapshots"') && ($query->bindings[count($query->bindings) - 1] ?? null) === $second['snapshot']) {
            $milestones[] = 'update:second';
        }
    });

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();

    // Each check's failure streaks are read after its snapshot is stamped, before the next check is read.
    expect($milestones)->toBe(['read:first', 'update:first', 'read:first', 'read:second', 'update:second', 'read:second']);
});

it('uses the partition-safe run reference when another partition holds the same check_run id', function (): void {
    // Place the colliding foreign run in the earlier partition (2026-10) so an unpartitioned id lookup reads it first.
    $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00Z'));
    $legacy = legacyLinkUpgrade();
    $foreign = Check::factory()->create(['type' => CheckKey::Uptime, 'latest_run_result' => CheckResult::Failed]);
    $earlierAt = CarbonImmutable::parse('2026-10-05T12:00:00Z');
    DB::table('check_runs')->insert([
        'id' => $legacy['run']->id,
        'check_id' => $foreign->id,
        'check_type' => CheckKey::Uptime->value,
        'result' => RunResult::Failed->value,
        'started_at' => $earlierAt,
        'ended_at' => $earlierAt,
        'summary' => 'uptime.down',
        'summary_params' => '{}',
        'metrics' => json_encode(['response_time_in_seconds' => 0.5], JSON_THROW_ON_ERROR),
        'evidence' => json_encode(['status_code' => 500], JSON_THROW_ON_ERROR),
    ]);
    $alert = legacyLinkAlert($legacy, ['run_ended_at' => $legacy['run']->ended_at->format('Y-m-d\TH:i:s.uP')]);

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();

    $crawlRun = CheckRun::query()->where('check_id', $legacy['check']->id)->forRun($legacy['run']->reference())->firstOrFail();
    $foreignRun = CheckRun::query()->where('check_id', $foreign->id)->where('id', $legacy['run']->id)->where('ended_at', $earlierAt)->firstOrFail();
    expect($legacy['check']->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and($crawlRun->result)->toBe(RunResult::Succeeded)
        ->and($crawlRun->summary)->toBe('broken_links.succeeded')
        ->and($foreignRun->result)->toBe(RunResult::Failed)
        ->and($foreignRun->summary)->toBe('uptime.down')
        ->and($alert->refresh()->suppressed)->toBeTrue();
});

it('rolls the edited run up again so its day is final and correct before and after the day is dropped', function (): void {
    // The run's day gets its own partition, which the drop proof checks as a whole.
    DB::statement('DROP TABLE check_runs_2026_10');
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $legacy = legacyLinkUpgrade();
    $this->travelTo(CarbonImmutable::parse('2026-10-06T01:00:00Z'));
    $this->artisan('heptapod:maintain-check-data', ['--recompute-range' => '2026-10-05T00:00:00Z,2026-10-06T00:00:00Z'])->assertSuccessful();
    $rollups = fn (): array => [CheckRunRollupHourly::query()->where('check_id', $legacy['check']->id)->sole(), CheckRunRollupDaily::query()->where('check_id', $legacy['check']->id)->sole()];
    expect(array_map(static fn (CheckRunRollupHourly|CheckRunRollupDaily $rollup): array => [$rollup->succeeded_count, $rollup->warning_count], $rollups()))->toBe([[0, 1], [0, 1]]);

    $this->travelTo(CarbonImmutable::parse('2026-10-07T10:00:00Z'));
    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();

    $metrics = array_filter($legacy['run']->refresh()->metrics ?? [], is_int(...));
    $corrected = [];
    foreach ($rollups() as $rollup) {
        expect([$rollup->succeeded_count, $rollup->warning_count])->toBe([1, 0])
            ->and($rollup->metric_sums)->toEqual($metrics)
            ->and($rollup->computed_at->equalTo(CarbonImmutable::parse('2026-10-07T10:00:00Z')))->toBeTrue();
        $corrected[] = $rollup->getAttributes();
    }
    // The day expires on November 5 and is dropped without a further rollup: its buckets were already final.
    $this->travelTo(CarbonImmutable::parse('2026-11-05T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_10_05') AS name")->name)->toBeNull()
        ->and(array_map(static fn (CheckRunRollupHourly|CheckRunRollupDaily $rollup): array => $rollup->getAttributes(), $rollups()))->toBe($corrected);
});

it('waits for running check data maintenance before it edits any run', function (): void {
    $legacy = legacyLinkUpgrade();
    config(['database.connections.pgsql_maintenance' => config('database.connections.pgsql')]);
    $maintenance = DB::connection('pgsql_maintenance');
    // The session lock CheckDataMaintenance holds for a whole run.
    $maintenance->select('SELECT pg_advisory_lock(73410201)');
    DB::statement("SET lock_timeout = '1s'");
    try {
        expect(fn (): int => Artisan::call('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true]))->toThrow(QueryException::class, 'lock timeout');
        expect($legacy['run']->refresh()->result)->toBe(RunResult::Warning)
            ->and(DB::table('crawl_snapshots')->where('id', $legacy['snapshot'])->value('classification_policy_version'))->toBeNull();
    } finally {
        DB::statement('RESET lock_timeout');
        $maintenance->select('SELECT pg_advisory_unlock(73410201)');
        DB::purge('pgsql_maintenance');
    }

    $this->artisan('heptapod:reclassify-links', ['--policy' => '2', '--no-interaction' => true])->assertSuccessful();
    expect($legacy['run']->refresh()->result)->toBe(RunResult::Succeeded);
});
