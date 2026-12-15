<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\DispatchNotifications;
use Heptapod\Actions\EmitMaintenanceCatchUps;
use Heptapod\Addons\Channels\RenderedAlert;
use Heptapod\Addons\Dns\DnsMetrics;
use Heptapod\Addons\Uptime\UptimeMetrics;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\MailCanaryInbox;
use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Contracts\RunPhase;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\AlertReminders;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Enums\NotificationMode;
use Heptapod\Events\Notifications\AlertConfirmation;
use Heptapod\Events\Notifications\NotificationMessage;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\CheckSnooze;
use Heptapod\Models\Client;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Testing\ClaimedRun;
use Heptapod\Testing\OffsetDatabaseClock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Support/NotificationChannels.php';

beforeEach(function (): void {
    $alertSettings = app(InstanceSettings::class);
    // Maintenance catch-up, not alert sensitivity: the former team behaviour.
    $alertSettings->alert_after_minutes = 10;
    $alertSettings->alert_confirms_other_checks = false;
    $alertSettings->alert_reminders = AlertReminders::Standard;
    $alertSettings->save();
});

function maintenanceDestination(): NotificationDestination
{
    return NotificationDestination::factory()->create(['channel' => 'webhook',
        'config' => app(ChannelRegistry::class)->get('webhook')->configSchema()->validateConfig([
            'url' => 'https://receiver.test/maintenance', 'secret' => 'secret-for-maintenance',
        ])]);
}

function maintenanceRule(NotificationDestination $destination, string $type): void
{
    notificationRule($destination, $type);
}

it('attributes a failed run to the catch-up-enabled overlapping window', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:10:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $check = Check::factory()->create(['failure_threshold' => 1]);
    MaintenancePeriod::factory()->create(['site_id' => $check->site_id, 'starts_at' => now()->subMinutes(5),
        'ends_at' => now()->addMinutes(10), 'catch_up_at_end' => false]);
    $catchUp = MaintenancePeriod::factory()->create(['site_id' => $check->site_id, 'starts_at' => now()->subMinutes(5),
        'ends_at' => now()->addMinutes(15), 'catch_up_at_end' => true]);
    $at = CarbonImmutable::now('UTC');
    $claim = ClaimedRun::start($check, $at->subSecond());
    $timings = array_fill_keys(['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time',
        'pretransfer_time', 'redirect_time', 'total_time', 'header_size', 'size_download', 'speed_download'], null);
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $claim->claimToken, $claim->startedAt, $at,
        new CheckOutcome(RunResult::Failed, 'uptime.failed', [],
            new UptimeMetrics(null, null, null, null, null, 0.2, $timings, $at->toIso8601String()))));
    expect(Incident::query()->sole()->opened_during_maintenance_window_id)->toBe($catchUp->id);
    maintenanceRule(maintenanceDestination(), 'site.down');
    $this->travel(20)->minutes();
    app()->call(new DispatchNotifications()->handle(...));
    app()->call(new DispatchNotifications()->handle(...));
    expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(1);
    catchUpStillFailing(Event::query()->where('type', 'maintenance.catch_up')->sole());
    $this->travel(1)->minute();
    app()->call(new DispatchNotifications()->handle(...));
    Http::assertSentCount(1);
});

it('groups catch-up by site and destination using each incident own rules, then dedupes a second dispatch', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $site = Site::factory()->create();
    $window = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->subHour(),
        'ends_at' => now()->subMinute(), 'catch_up_at_end' => true]);
    $uptime = Check::factory()->for($site)->create(['type' => CheckKey::Uptime]);
    $certificate = Check::factory()->for($site)->create(['type' => CheckKey::CertificateHealth]);
    foreach ([$uptime, $certificate] as $check) {
        $incident = Incident::factory()->create(['site_id' => $site->id, 'check_id' => $check->id,
            'opened_at' => now()->subMinutes(30), 'opened_during_maintenance_window_id' => $window->id]);
        Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
            'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
            'occurred_at' => $incident->opened_at, 'suppressed' => true, 'suppression_reason' => 'maintenance',
            'notification_routed_at' => now()->subMinutes(29)]);
    }
    $onlyUptime = maintenanceDestination();
    $onlyCertificate = maintenanceDestination();
    $both = maintenanceDestination();
    $both->update(['locale' => 'de']);
    maintenanceRule($onlyUptime, 'site.down');
    maintenanceRule($onlyCertificate, 'check.failing');
    maintenanceRule($both, 'site.down');
    maintenanceRule($both, 'check.failing');
    app()->call(new DispatchNotifications()->handle(...));
    app()->call(new DispatchNotifications()->handle(...));
    expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(3)
        ->and(Delivery::query()->whereHas('event', fn ($query) => $query->where('type', 'maintenance.catch_up'))->count())->toBe(3)
        ->and(DB::table('maintenance_catch_up_incidents')->count())->toBe(4)
        ->and($window->fresh()->catch_up_processed_at)->not->toBeNull();
    $counts = Delivery::query()->whereHas('event', fn ($query) => $query->where('type', 'maintenance.catch_up'))
        ->get()->mapWithKeys(fn (Delivery $delivery): array => [$delivery->destination_id => $delivery->event->payload['count']])->sortKeys();
    expect($counts->all())->toBe([$onlyUptime->id => 1, $onlyCertificate->id => 1, $both->id => 2]);
    Http::assertSentCount(0);
    Event::query()->where('type', 'maintenance.catch_up')->get()->each(static fn (Event $catchUp) => catchUpStillFailing($catchUp));
    $this->travel(1)->minute();
    app()->call(new DispatchNotifications()->handle(...));
    Http::assertSentCount(3);
    $bothEvent = Delivery::query()->where('destination_id', $both->id)->sole()->event;
    $rendered = new RenderedAlert(app(NotificationMessage::class)->build($bothEvent), 'de', 'Europe/Berlin',
        'Example', 'https://example.test');
    expect($rendered->details())->toContain('Erreichbarkeit', 'Zertifikat');
    $recovered = Incident::query()->where('check_id', $certificate->id)->sole();
    $recovered->update(['resolved_at' => now()]);
    Event::factory()->create(['site_id' => $site->id, 'check_id' => $certificate->id,
        'incident_id' => $recovered->id, 'type' => 'incident.resolved', 'cause' => 'failed',
        'from_result' => CheckResult::Failed, 'to_result' => CheckResult::Succeeded]);
    maintenanceRule($onlyCertificate, 'check.recovered');
    app()->call(new DispatchNotifications()->handle(...));
    expect(Delivery::query()->where('destination_id', $onlyCertificate->id)
        ->whereHas('event', fn ($query) => $query->where('type', 'incident.resolved'))
        ->where('state', 'sent')->count())->toBe(1);
});

it('excludes actively snoozed checks before grouping catch-up for a shared recipient', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $site = Site::factory()->create();
    $window = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->subHour(),
        'ends_at' => now()->subMinute(), 'catch_up_at_end' => true]);
    $incidents = [];
    foreach ([false, true] as $snoozed) {
        $check = Check::factory()->create(['site_id' => $site->id,
            'type' => $snoozed ? CheckKey::CertificateHealth : CheckKey::Uptime]);
        if ($snoozed) {
            CheckSnooze::factory()->create(['check_id' => $check->id,
                'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour()]);
        }
        $incident = Incident::factory()->create(['site_id' => $site->id, 'check_id' => $check->id,
            'opened_at' => now()->subMinutes(30), 'opened_during_maintenance_window_id' => $window->id]);
        Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
            'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
            'suppressed' => true, 'suppression_reason' => 'maintenance']);
        $incidents[$snoozed ? 'snoozed' : 'eligible'] = $incident;
    }
    $destination = maintenanceDestination();
    maintenanceRule($destination, 'site.down');
    maintenanceRule($destination, 'check.failing');
    app()->call(new DispatchNotifications()->handle(...));
    $event = Event::query()->where('type', 'maintenance.catch_up')->sole();
    expect($event->payload['count'])->toBe(1)
        ->and(DB::table('maintenance_catch_up_incidents')->where('event_id', $event->id)->pluck('incident_id')->all())
        ->toBe([$incidents['eligible']->id])
        ->and(DB::table('maintenance_catch_up_incidents')->where('incident_id', $incidents['snoozed']->id)->exists())
        ->toBeFalse();
    catchUpStillFailing($event);
    $this->travel(1)->minute();
    app()->call(new DispatchNotifications()->handle(...));
    Http::assertSentCount(1);
});

it('holds only overlapping site recipients and does not repeat catch-up for other sites', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $client = Client::factory()->create();
    $sites = Site::factory()->for($client)->count(2)->create();
    $window = MaintenancePeriod::query()->create(['target_type' => 'client', 'target_id' => $client->id,
        'starts_at' => now()->subHour(), 'ends_at' => now()->subMinute(), 'catch_up_at_end' => true]);
    MaintenancePeriod::factory()->create(['site_id' => $sites[1]->id, 'starts_at' => now()->subMinute(),
        'ends_at' => now()->addMinutes(5), 'catch_up_at_end' => false]);
    foreach ($sites as $site) {
        $check = Check::factory()->create(['site_id' => $site->id]);
        $incident = Incident::factory()->create(['check_id' => $check->id, 'site_id' => $site->id,
            'opened_at' => now()->subMinutes(30), 'opened_during_maintenance_window_id' => $window->id]);
        Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
            'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
            'suppressed' => true, 'suppression_reason' => 'maintenance']);
    }
    maintenanceRule(maintenanceDestination(), 'site.down');
    app()->call(new DispatchNotifications()->handle(...));
    expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(1)
        ->and($window->fresh()->catch_up_processed_at)->toBeNull();
    $this->travel(5)->minutes();
    app()->call(new DispatchNotifications()->handle(...));
    app()->call(new DispatchNotifications()->handle(...));
    expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(2)
        ->and($window->fresh()->catch_up_processed_at)->not->toBeNull();
    Event::query()->where('type', 'maintenance.catch_up')->get()->each(static fn (Event $catchUp) => catchUpStillFailing($catchUp));
    $this->travel(1)->minute();
    app()->call(new DispatchNotifications()->handle(...));
    Http::assertSentCount(2);
});

it('does not let twenty blocked windows starve a later eligible catch-up', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $client = Client::factory()->create();
    MaintenancePeriod::query()->create(['target_type' => 'client', 'target_id' => $client->id,
        'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'catch_up_at_end' => false]);
    $blocked = [];
    for ($i = 0; $i < 20; $i++) {
        $site = Site::factory()->for($client)->create();
        $window = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->subHour(),
            'ends_at' => now()->subMinutes(30), 'catch_up_at_end' => true]);
        $check = Check::factory()->create(['site_id' => $site->id]);
        $incident = Incident::factory()->create(['site_id' => $site->id, 'check_id' => $check->id,
            'opened_at' => now()->subMinutes(45), 'opened_during_maintenance_window_id' => $window->id]);
        Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
            'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
            'suppressed' => true, 'suppression_reason' => 'maintenance']);
        $blocked[] = $window->id;
    }
    $eligible = Site::factory()->create();
    $ready = MaintenancePeriod::factory()->create(['site_id' => $eligible->id,
        'starts_at' => now()->subHour(), 'ends_at' => now()->subMinutes(20), 'catch_up_at_end' => true]);
    $check = Check::factory()->create(['site_id' => $eligible->id]);
    $incident = Incident::factory()->create(['site_id' => $eligible->id, 'check_id' => $check->id,
        'opened_at' => now()->subMinutes(40), 'opened_during_maintenance_window_id' => $ready->id]);
    Event::factory()->create(['site_id' => $eligible->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
        'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
        'suppressed' => true, 'suppression_reason' => 'maintenance']);
    maintenanceRule(maintenanceDestination(), 'site.down');
    app()->call(new DispatchNotifications()->handle(...));
    expect($ready->fresh()->catch_up_processed_at)->not->toBeNull()
        ->and(MaintenancePeriod::query()->whereIn('id', $blocked)->whereNull('catch_up_processed_at')->count())->toBe(20)
        ->and(Event::query()->where('type', 'maintenance.catch_up')->where('site_id', $eligible->id)->count())->toBe(1);
    catchUpStillFailing(Event::query()->where('type', 'maintenance.catch_up')->sole());
    $this->travel(1)->minute();
    app()->call(new DispatchNotifications()->handle(...));
    Http::assertSentCount(1);
});

it('serializes catch-up against two independent schedulers', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $site = Site::factory()->create();
    $window = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->subHour(),
        'ends_at' => now()->subMinute(), 'catch_up_at_end' => true]);
    $check = Check::factory()->create(['site_id' => $site->id]);
    $incident = Incident::factory()->create(['site_id' => $site->id, 'check_id' => $check->id,
        'opened_at' => now()->subMinutes(30), 'opened_during_maintenance_window_id' => $window->id]);
    Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
        'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
        'suppressed' => true, 'suppression_reason' => 'maintenance']);
    maintenanceRule(maintenanceDestination(), 'site.down');
    DB::commit();
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse('2026-10-04T00:30:00Z'));
        app(Heptapod\Actions\EmitMaintenanceCatchUps::class)();
        PHP;
    $processes = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $process = new Process([PHP_BINARY, '-r', $code], base_path(),
                ['APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.pgsql.database')], timeout: 20);
            $process->start();
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        }
        expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(1)
            ->and(Delivery::query()->count())->toBe(1);
    } finally {
        foreach ($processes as $process) {
            $process->stop();
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        DB::beginTransaction();
    }
});

it('alerts on the first post-window reminder without catch-up and permits later recovery', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    config(['notifications.renotify_intervals_seconds' => [3600]]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $check = Check::factory()->create(['latest_run_result' => CheckResult::Failed]);
    $window = MaintenancePeriod::factory()->create(['site_id' => $check->site_id,
        'starts_at' => now()->subHours(2), 'ends_at' => now()->subMinute(), 'catch_up_at_end' => false]);
    $incident = Incident::factory()->create(['check_id' => $check->id, 'site_id' => $check->site_id,
        'opened_at' => now()->subMinutes(90), 'opened_during_maintenance_window_id' => $window->id]);
    Event::factory()->create(['site_id' => $check->site_id, 'check_id' => $check->id, 'incident_id' => $incident->id,
        'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
        'occurred_at' => $incident->opened_at, 'suppressed' => true, 'suppression_reason' => 'maintenance']);
    maintenanceRule(maintenanceDestination(), 'site.down');
    app()->call(new DispatchNotifications()->handle(...));
    expect(Delivery::query()->whereHas('event', fn ($query) => $query->where('type', 'incident.still_down'))
        ->where('state', 'sent')->count())->toBe(1);
    $incident->update(['resolved_at' => now()]);
    Event::factory()->create(['site_id' => $check->site_id, 'check_id' => $check->id, 'incident_id' => $incident->id,
        'type' => 'incident.resolved', 'cause' => 'failed', 'from_result' => CheckResult::Failed,
        'to_result' => CheckResult::Succeeded]);
    maintenanceRule(NotificationDestination::query()->sole(), 'site.recovered');
    app()->call(new DispatchNotifications()->handle(...));
    expect(Delivery::query()->whereHas('event', fn ($query) => $query->where('type', 'incident.resolved'))
        ->where('state', 'sent')->count())->toBe(1);
});

/**
 * An hourly DNS check in a catch-up window from 23:55 to 00:20 that fails at 00:00. Its ID fixes its regular slot at minute
 * 49:14 (CheckSchedule), well after the 10-minute confirming re-runs.
 */
function maintenanceDnsIncident(RunResult $opening = RunResult::Failed): Check
{
    test()->travelTo(CarbonImmutable::parse('2026-10-04T00:00:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $check = Check::factory()->create(['id' => 1000204, 'type' => CheckKey::Dns, 'failure_threshold' => 1, 'interval_seconds' => 3600,
        'config' => app(CheckRegistry::class)->get(CheckKey::Dns)->definition()->configSchema->validateConfig([])]);
    expect(crc32((string) $check->id) % 3600)->toBe(2954);
    $window = MaintenancePeriod::factory()->create(['site_id' => $check->site_id, 'starts_at' => now()->subMinutes(5),
        'ends_at' => now()->addMinutes(20), 'catch_up_at_end' => true]);
    maintenanceDnsRun($check, $opening);
    expect(Incident::query()->sole()->opened_during_maintenance_window_id)->toBe($window->id);
    $check->update(['next_run_at' => now()->addHour()]);

    return $check;
}

/** A DNS run of $check that started a second ago and ends now. */
function maintenanceDnsRun(Check $check, RunResult $result): void
{
    $claim = ClaimedRun::start($check->fresh(), CarbonImmutable::now('UTC')->subSecond());
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $claim->claimToken, $claim->startedAt, CarbonImmutable::now('UTC'),
        match ($result) {
            RunResult::Failed => new CheckOutcome(RunResult::Failed, 'dns.issue.records_missing', ['types' => 'AAAA'], new DnsMetrics(1, 1, false)),
            RunResult::Errored => new CheckOutcome(RunResult::Errored, 'checks.engine.errored', [], null, error: new CheckError(RuntimeException::class, 'Resolver timed out')),
            default => new CheckOutcome(RunResult::Succeeded, 'dns.succeeded', [], new DnsMetrics(1, 0, false)),
        }));
}

function sentCatchUps(): int
{
    return Delivery::query()->where('state', 'sent')->whereHas('event', fn ($query) => $query->where('type', 'maintenance.catch_up'))->count();
}

it('sends a catch-up only when the first run after the window still fails', function (RunResult $firstRunAfter, int $alerts): void {
    $check = maintenanceDnsIncident();
    $destination = maintenanceDestination();
    maintenanceRule($destination, 'check.failing');
    maintenanceRule($destination, 'check.recovered');

    $this->travel(21)->minutes();
    app()->call(new DispatchNotifications()->handle(...));
    // The catch-up waits for the first run after the window; an hourly check runs again as soon as a confirmation would.
    expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(1)
        ->and($check->fresh()->next_run_at->toIso8601String())->toBe('2026-10-04T00:31:00+00:00');
    Http::assertSentCount(0);

    $this->travel(10)->minutes();
    maintenanceDnsRun($check, $firstRunAfter);
    app()->call(new DispatchNotifications()->handle(...));
    app()->call(new DispatchNotifications()->handle(...));

    expect(sentCatchUps())->toBe($alerts)
        ->and(Incident::query()->sole()->resolved_at === null)->toBe($firstRunAfter === RunResult::Failed);
    if ($alerts === 0) {
        expect(Delivery::query()->sole()->suppression_reason)->toBe(AlertConfirmation::SuppressionReason);
    }
    Http::assertSentCount($alerts);
})->with(['recovered in the first run after the window' => [RunResult::Succeeded, 0], 'still failing in that run' => [RunResult::Failed, 1]]);

it('does not let a run that started during the window confirm the catch-up, and re-runs soon after it', function (): void {
    $check = maintenanceDnsIncident();
    maintenanceRule(maintenanceDestination(), 'check.failing');
    // A slow scheduled run starts at 00:19, inside the window, and ends after the catch-up.
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:19:00Z'));
    OffsetDatabaseClock::use(0);
    Bus::fake([RunCheck::class]);
    $check->update(['next_run_at' => now()]);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    // The engine's scheduled claim of the due check.
    $check->refresh()->update(['manual_run' => false]);
    $token = $check->refresh()->claim_token ?? throw new LogicException('The claim must have a token.');
    $check->forceFill(['run_started_at' => now(), 'active_run_id' => DB::scalar("SELECT nextval('check_runs_id_seq')")])->save();
    CheckRunAttempt::query()->where('claim_token', $token)->update(['phase' => RunPhase::Running, 'started_at' => now()]);
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:21:00Z'));
    app()->call(new DispatchNotifications()->handle(...));

    $this->travel(1)->minutes();
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $token, CarbonImmutable::parse('2026-10-04T00:19:00Z'), CarbonImmutable::now('UTC'),
        new CheckOutcome(RunResult::Failed, 'dns.issue.records_missing', ['types' => 'AAAA'], new DnsMetrics(1, 1, false))));
    app()->call(new DispatchNotifications()->handle(...));
    expect(sentCatchUps())->toBe(0)
        ->and($check->fresh()->next_run_at->toIso8601String())->toBe('2026-10-04T00:32:00+00:00');
    Http::assertSentCount(0);

    $this->travel(10)->minutes();
    maintenanceDnsRun($check, RunResult::Failed);
    app()->call(new DispatchNotifications()->handle(...));
    expect(sentCatchUps())->toBe(1);
    Http::assertSentCount(1);
});

it('keeps an unconfirmed Check error catch-up out of the digest until the first run after the window confirms it', function (): void {
    $check = maintenanceDnsIncident(RunResult::Errored);
    $digest = notificationRoute(maintenanceDestination(), [NotificationCategory::CheckError], NotificationMode::Digest);
    notificationSchedule($digest, ['digest_time' => '00:25']);
    $this->travel(21)->minutes();
    app()->call(new DispatchNotifications()->handle(...));
    expect(Delivery::query()->where('destination_id', $digest->id)->sole()->digest)->toBeTrue();

    // The digest at 00:25 leaves the waiting catch-up out.
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:25:00Z'));
    app()->call(new DispatchNotifications()->handle(...));
    expect(Event::query()->where('type', 'notification.digest')->count())->toBe(0)
        ->and(Delivery::query()->where('destination_id', $digest->id)->sole()->only(['state', 'suppressed']))->toEqual(['state' => DeliveryState::Pending, 'suppressed' => false]);

    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:31:00Z'));
    maintenanceDnsRun($check, RunResult::Errored);
    app()->call(new DispatchNotifications()->handle(...));
    expect(Event::query()->where('type', 'notification.digest')->count())->toBe(1);
});

it('awaits a confirming run for a pending catch-up exactly when the engine does', function (bool $catchUp, bool $resolved, ?array $run, bool $awaits): void {
    // The same cases as the engine's db_integration test: an uptime check, so only the catch-up can require the run.
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $check = Check::factory()->create(['type' => CheckKey::Uptime]);
    $at = now()->subMinutes(5);
    if ($catchUp) {
        $incident = Incident::factory()->create(['check_id' => $check->id, 'site_id' => $check->site_id, 'cause' => 'errored',
            'opened_at' => $at->subMinutes(30), 'resolved_at' => $resolved ? $at->subMinute() : null]);
        $event = Event::factory()->create(['site_id' => $check->site_id, 'check_id' => $check->id, 'incident_id' => $incident->id,
            'type' => 'maintenance.catch_up', 'cause' => 'errored', 'occurred_at' => $at, 'payload' => []]);
        DB::table('maintenance_catch_up_incidents')->insert(['event_id' => $event->id, 'incident_id' => $incident->id]);
        if ($run !== null) {
            CheckRun::factory()->for($check)->create(['result' => RunResult::Failed, 'summary' => 'uptime.status',
                'started_at' => $at->addSeconds($run[0]), 'ended_at' => $at->addSeconds($run[1])]);
        }
    }

    expect(AlertConfirmation::awaitsConfirmingRun($check, $check->site))->toBe($awaits);
})->with([
    'no catch-up' => [false, false, null, false],
    'pending catch-up' => [true, false, null, true],
    'run started in the window' => [true, false, [-60, 60], true],
    'run started after the window' => [true, false, [10, 20], false],
    'incident resolved' => [true, true, null, false],
]);

it('skips recovered incidents and does not catch up legacy windows', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $window = MaintenancePeriod::factory()->create(['starts_at' => now()->subHour(), 'ends_at' => now()->subMinute(),
        'catch_up_at_end' => true]);
    $check = Check::factory()->create(['site_id' => $window->site_id]);
    Incident::factory()->create(['check_id' => $check->id, 'site_id' => $window->site_id,
        'opened_during_maintenance_window_id' => $window->id, 'resolved_at' => now()->subMinutes(10)]);
    MaintenancePeriod::factory()->create(['site_id' => $window->site_id, 'starts_at' => now()->subHour(),
        'ends_at' => now()->subMinute(), 'catch_up_at_end' => false]);
    app(EmitMaintenanceCatchUps::class)();
    expect(Event::query()->where('type', 'maintenance.catch_up')->count())->toBe(0)
        ->and($window->fresh()->catch_up_processed_at)->not->toBeNull();
});

it('catches up nothing for a check whose type cannot run now', function (string $state): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    config(['notifications.renotify_intervals_seconds' => null]);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/maintenance' => Http::response([], 200)]);
    $site = Site::factory()->create();
    $window = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->subHour(),
        'ends_at' => now()->subMinute(), 'catch_up_at_end' => true]);
    $incidents = [];
    foreach ([CheckKey::Uptime, CheckKey::MailDelivery] as $type) {
        $check = Check::factory()->create(['site_id' => $site->id, 'type' => $type]);
        $incident = Incident::factory()->create(['site_id' => $site->id, 'check_id' => $check->id,
            'opened_at' => now()->subMinutes(30), 'opened_during_maintenance_window_id' => $window->id]);
        Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
            'type' => 'incident.opened', 'cause' => 'failed', 'to_result' => CheckResult::Failed,
            'suppressed' => true, 'suppression_reason' => 'maintenance']);
        $incidents[$type->value] = $incident->id;
    }
    $destination = maintenanceDestination();
    maintenanceRule($destination, 'site.down');
    maintenanceRule($destination, 'check.failing');
    config(['heptapod.features.mail_delivery' => $state !== 'feature off']);
    InstanceFeature::MailDelivery->turn(true);
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = 'canary@example.com';
    $settings->save();
    app(CanaryMailRelaySecret::class)->replace('hpm_catch_up');
    if ($state === 'addon unbound') {
        app()->offsetUnset(MailCanaryInbox::class);
    }

    app()->call(new DispatchNotifications()->handle(...));

    $caughtUp = DB::table('maintenance_catch_up_incidents')->pluck('incident_id')->all();
    expect($caughtUp)->toContain($incidents['uptime'])
        ->and(in_array($incidents['mail_delivery'], $caughtUp, true))->toBe($state === 'on');
})->with(['on', 'feature off', 'addon unbound']);
