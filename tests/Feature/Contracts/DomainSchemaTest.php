<?php

use Carbon\CarbonImmutable;
use Heptapod\Actions\DeleteSite;
use Heptapod\Checks\History\CheckDataMaintenance;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\NotificationSuppression;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\SuppressionComponent;
use Heptapod\Contracts\SuppressionSubject;
use Heptapod\Enums\Capability;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunRollupDaily;
use Heptapod\Models\CheckRunRollupHourly;
use Heptapod\Models\CheckSnooze;
use Heptapod\Models\Client;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(RefreshDatabase::class);

it('creates every core model factory on Postgres and retains required relationships', function (): void {
    expect(DB::getDriverName())->toBe('pgsql');
    foreach ([Site::class, Check::class, CheckRun::class, CheckSnooze::class, Incident::class, Event::class, CheckRunRollupHourly::class, CheckRunRollupDaily::class, DispatcherHeartbeat::class, Client::class, User::class] as $model) {
        expect($model::factory()->create()->exists)->toBeTrue();
    }
    $site = Site::factory()->create(['crawler_headers' => [['name' => 'Authorization', 'value' => 'crawler-secret']]]);
    $site->attachTag('Production');
    expect($site->fresh()->tags->first()->name)->toBe('Production');
    expect($site->toJson())->not->toContain('crawler-secret');
    expect(DB::table('sites')->where('id', $site->id)->value('crawler_headers'))->not->toContain('crawler-secret');
    expect(Check::factory()->create()->failure_threshold)->toBe(2);
    expect(Check::factory()->create(['type' => CheckKey::Performance])->failure_threshold)->toBe(1);
});

it('creates daily partitions for the retention window up to the horizon with composite primary key and routes sequence allocated runs', function (): void {
    $epoch = array_map(fn (string $epochMonth): string => 'check_runs_'.str_replace('-', '_', $epochMonth), TestCase::CheckRunPartitionEpochMonths);
    $today = CarbonImmutable::now('UTC')->startOfDay();
    $pk = DB::selectOne("SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conrelid = 'check_runs'::regclass AND contype = 'p'");
    expect($pk->definition)->toBe('PRIMARY KEY (id, ended_at)');
    $runs = [];
    $migrated = [];
    for ($offset = -config()->integer('monitoring.raw_retention_days'); $offset <= CheckDataMaintenance::PartitionDaysAhead; $offset++) {
        $ended = $today->addDays($offset)->addHours(12);
        $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended]);
        $runs[] = $run->id;
        $table = DB::selectOne('SELECT tableoid::regclass::text AS name FROM check_runs WHERE id = ? AND ended_at = ?', [$run->id, $ended]);
        // The test suite replaces the migrated days inside its epoch months with the whole month.
        expect($table->name)->toBeIn(['check_runs_'.$ended->format('Y_m_d'), ...array_intersect($epoch, ['check_runs_'.$ended->format('Y_m')])]);
        $migrated[] = $table->name;
    }
    expect(array_unique($runs))->toHaveCount(config()->integer('monitoring.raw_retention_days') + CheckDataMaintenance::PartitionDaysAhead + 1);
    $names = array_column(DB::select("SELECT inhrelid::regclass::text AS name FROM pg_inherits WHERE inhparent = 'check_runs'::regclass"), 'name');
    expect(array_values(array_diff($names, $migrated, $epoch)))->toBe([]);
});

it('scopes run updates and deletes by physical identity even if an explicit import duplicates an id', function (): void {
    $ended = CarbonImmutable::now('UTC')->startOfSecond()->addMicroseconds(123456);
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended]);
    $other = CheckRun::factory()->create(['id' => $run->id, 'started_at' => $ended->subSecond(), 'ended_at' => $ended->addMicrosecond()]);
    expect($run->fresh()->ended_at->format('u'))->toBe('123456');
    $run->update(['summary' => 'changed']);
    expect($other->fresh()->summary)->not->toBe('changed');
    $run->delete();
    expect(CheckRun::query()->forRun($other->reference())->exists())->toBeTrue();
});

it('retains incident evidence and latest snapshot pointers after a raw partition is dropped', function (): void {
    $ended = CarbonImmutable::now('UTC')->startOfMonth()->subMonth()->addDay();
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended, 'evidence' => ['status_code' => 503]]);
    $run->check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $ended]);
    $incident = Incident::factory()->create(['check_id' => $run->check_id, 'evidence' => $run->evidence]);
    DB::statement('DROP TABLE check_runs_'.$ended->format('Y_m'));
    expect($incident->fresh()->evidence)->toBe(['status_code' => 503]);
    expect($run->check->fresh()->latest_run_id)->toBe($run->id);
});

it('keeps empty restricted Member client scope restricted', function (): void {
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole('Member');
    $client = Client::factory()->create();
    $user->clients()->attach($client);
    expect(Capability::ViewClient->allows($user, $client->id))->toBeTrue();
    $user->clients()->detach();
    expect(Capability::ViewClient->allows($user->fresh(), $client->id))->toBeFalse();
    $user->update(['client_scope' => ClientScope::All]);
    expect(Capability::ViewClient->allows($user, $client->id))->toBeTrue();
});

it('protects the seeded internal client at the database boundary', function (): void {
    $internal = Client::query()->where('is_internal', true)->sole();
    expect(fn () => $internal->delete())->toThrow(QueryException::class);
});

it('evaluates snoozes at event time and keeps unsnooze history', function (): void {
    $at = CarbonImmutable::now('UTC')->startOfSecond()->addMicroseconds(500000)->setTimezone('Europe/Berlin');
    $snooze = CheckSnooze::factory()->create(['starts_at' => $at, 'ends_at' => $at->addHour()]);
    $service = app(NotificationSuppression::class);
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at->subMicrosecond())->suppressed)->toBeFalse();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at)->reason)->toBe('snooze');
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at->addHour()->subMicrosecond())->suppressed)->toBeTrue();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at->addHour())->suppressed)->toBeFalse();
    $snooze->update(['unsnoozed_at' => $at->addMinute(), 'unsnoozed_by' => 'Operator']);
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at)->suppressed)->toBeTrue();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at->addMinute()->subMicrosecond())->suppressed)->toBeTrue();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at->addMinute())->suppressed)->toBeFalse();
    expect(CheckSnooze::query()->count())->toBe(1);
});

it('distinguishes component snoozes while whole-check snoozes cover every component', function (SuppressionComponent $type): void {
    $at = CarbonImmutable::now('UTC')->startOfSecond()->addMicroseconds(500000)->setTimezone('Europe/Berlin');
    $snooze = CheckSnooze::factory()->create([
        'component_type' => $type, 'component_id' => 10, 'starts_at' => $at, 'ends_at' => $at->addMinute(),
    ])->refresh();
    $service = app(NotificationSuppression::class);
    $subject = new SuppressionSubject($snooze->check_id, $type, 10);
    $otherType = $type === SuppressionComponent::Cron ? SuppressionComponent::ApplicationHealth : SuppressionComponent::Cron;
    expect($service->isSuppressed($subject, $at->subMicrosecond())->suppressed)->toBeFalse();
    expect($service->isSuppressed($subject, $at)->reason)->toBe('snooze');
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id, $type, 11), $at)->suppressed)->toBeFalse();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id, $otherType, 10), $at)->suppressed)->toBeFalse();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id), $at)->suppressed)->toBeFalse();
    expect($service->isSuppressed(new SuppressionSubject(Check::factory()->create()->id, $type, 10), $at)->suppressed)->toBeFalse();
    expect($service->isSuppressed($subject, $at->addMinute()->subMicrosecond())->suppressed)->toBeTrue();
    expect($service->isSuppressed($subject, $at->addMinute())->suppressed)->toBeFalse();
    $snooze->update(['unsnoozed_at' => $at->addSecond(), 'unsnoozed_by' => 'Operator']);
    expect($service->isSuppressed($subject, $at->addSecond()->subMicrosecond())->suppressed)->toBeTrue();
    expect($service->isSuppressed($subject, $at->addSecond())->suppressed)->toBeFalse();
    CheckSnooze::factory()->create(['check_id' => $snooze->check_id, 'starts_at' => $at, 'ends_at' => $at->addMinute()]);
    expect($service->isSuppressed($subject, $at->addSecond())->suppressed)->toBeTrue();
    expect($service->isSuppressed(new SuppressionSubject($snooze->check_id, $type, 11), $at)->suppressed)->toBeTrue();
})->with(SuppressionComponent::cases());

it('rejects incomplete or invalid snooze subjects in the core store', function (array $subject): void {
    $snooze = CheckSnooze::factory()->create();
    expect(fn () => DB::table('check_snoozes')->where('id', $snooze->id)->update($subject))->toThrow(QueryException::class);
})->with([
    [['component_type' => 'cron', 'component_id' => null]],
    [['component_type' => null, 'component_id' => 10]],
    [['component_type' => 'cron', 'component_id' => 0]],
    [['component_type' => 'dns', 'component_id' => 10]],
]);

it('rejects duplicate site check identities', function (): void {
    $check = Check::factory()->create();
    expect(fn () => Check::factory()->create(['site_id' => $check->site_id]))->toThrow(QueryException::class);
});

it('keeps error runs without metrics distinct from metric samples', function (): void {
    $check = Check::factory()->create();
    $error = CheckRun::factory()->create(['check_id' => $check->id, 'result' => RunResult::Errored, 'metrics' => null, 'error' => '{"class":"RuntimeException","message":"Probe deadline exceeded"}'])->refresh();
    $sample = CheckRun::factory()->create(['check_id' => $check->id, 'metrics' => ['total_time_in_seconds' => 1.2]])->refresh();
    expect($error->metrics)->toBeNull();
    expect($sample->metrics)->toBe(['total_time_in_seconds' => 1.2]);
});

it('round trips a retained run reference without losing its physical microsecond identity', function (): void {
    $ended = CarbonImmutable::now('UTC')->startOfSecond()->addMicroseconds(123456)->setTimezone('Europe/Berlin');
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended])->refresh();
    $json = json_decode($run->reference()->toJson(), true, flags: JSON_THROW_ON_ERROR);
    expect($json['endedAt'])->toBe($ended->utc()->format('Y-m-d\TH:i:s.uP'));
    $reference = RunReference::from($json);
    expect(CheckRun::query()->forRun($reference)->sole()->id)->toBe($run->id);
});

it('persists exactly the twelve supported check identities', function (): void {
    $site = Site::factory()->create();
    foreach (CheckKey::cases() as $type) {
        $check = Check::factory()->create(['site_id' => $site->id, 'type' => $type])->refresh();
        expect($check->type)->toBe($type);
    }
    expect($site->checks()->count())->toBe(12);
});

it('cannot persist a successful run without metric observations', function (): void {
    expect(fn () => CheckRun::factory()->create(['result' => RunResult::Succeeded, 'metrics' => null]))->toThrow(QueryException::class);
});

function renameRiDeleteTrigger(string $table, string $constraint, string $targetName): void
{
    $current = DB::scalar(
        "SELECT t.tgname FROM pg_trigger t JOIN pg_constraint c ON c.oid = t.tgconstraint JOIN pg_proc p ON p.oid = t.tgfoid
         WHERE c.conname = ? AND p.proname IN ('RI_FKey_cascade_del', 'RI_FKey_setnull_del')",
        [$constraint],
    );
    expect($current)->toBeString();
    DB::statement(sprintf('ALTER TRIGGER "%s" ON %s RENAME TO "%s"', $current, $table, $targetName));
}

it('detaches retained events when deleting a site regardless of foreign key trigger order and preserves surviving links', function (): void {
    // Force Postgres to fire events' SET NULL RI trigger before the cascading checks/incidents RI triggers.
    renameRiDeleteTrigger('sites', 'events_site_id_foreign', 'a_01_events_site_setnull');
    renameRiDeleteTrigger('sites', 'checks_site_id_foreign', 'a_02_checks_site_cascade');
    renameRiDeleteTrigger('sites', 'incidents_site_id_foreign', 'a_03_incidents_site_cascade');

    $site = Site::factory()->create();
    $check = Check::factory()->for($site)->create();
    $incident = Incident::factory()->for($check)->create(['resolved_at' => now()]);

    $otherSite = Site::factory()->create();
    $otherCheck = Check::factory()->for($otherSite)->create();
    $otherIncident = Incident::factory()->for($otherCheck)->create(['resolved_at' => now()]);

    $incidentEvent = Event::factory()->for($check)->create(['type' => 'incident.resolved', 'incident_id' => $incident->id, 'notification_routed_at' => now()]);
    $checkOnlyEvent = Event::factory()->for($check)->create(['incident_id' => null, 'notification_routed_at' => now()]);
    $survivingLinksEvent = Event::factory()->create(['site_id' => $site->id, 'check_id' => $otherCheck->id, 'incident_id' => $otherIncident->id, 'notification_routed_at' => now()]);
    $crossSiteEvent = Event::factory()->create(['site_id' => $otherSite->id, 'check_id' => $check->id, 'incident_id' => $incident->id, 'notification_routed_at' => now()]);

    app(DeleteSite::class)($site);

    expect($incidentEvent->fresh()->site_id)->toBeNull()
        ->and($incidentEvent->fresh()->check_id)->toBeNull()
        ->and($incidentEvent->fresh()->incident_id)->toBeNull()
        ->and($checkOnlyEvent->fresh()->site_id)->toBeNull()
        ->and($checkOnlyEvent->fresh()->check_id)->toBeNull()
        ->and($checkOnlyEvent->fresh()->incident_id)->toBeNull()
        ->and($survivingLinksEvent->fresh()->site_id)->toBeNull()
        ->and($survivingLinksEvent->fresh()->check_id)->toBe($otherCheck->id)
        ->and($survivingLinksEvent->fresh()->incident_id)->toBe($otherIncident->id)
        ->and($crossSiteEvent->fresh()->site_id)->toBe($otherSite->id)
        ->and($crossSiteEvent->fresh()->check_id)->toBeNull()
        ->and($crossSiteEvent->fresh()->incident_id)->toBeNull();
});

it('detaches retained events when deleting a check regardless of foreign key trigger order and preserves surviving links', function (): void {
    // Force Postgres to fire events' SET NULL RI trigger before the cascading incidents RI trigger.
    renameRiDeleteTrigger('checks', 'events_check_id_foreign', 'a_01_events_check_setnull');
    renameRiDeleteTrigger('checks', 'incidents_check_id_foreign', 'a_02_incidents_check_cascade');

    $keptSite = Site::factory()->create();
    $removedCheck = Check::factory()->for($keptSite)->create(['type' => CheckKey::Uptime]);
    $removedIncident = Incident::factory()->for($removedCheck)->create(['resolved_at' => now()]);
    $otherCheck = Check::factory()->for($keptSite)->create(['type' => CheckKey::Performance]);
    $otherIncident = Incident::factory()->for($otherCheck)->create(['resolved_at' => now()]);

    $checkEvent = Event::factory()->for($removedCheck)->create(['type' => 'incident.resolved', 'incident_id' => $removedIncident->id, 'notification_routed_at' => now()]);
    $survivingIncidentEvent = Event::factory()->for($removedCheck)->create(['incident_id' => $otherIncident->id, 'notification_routed_at' => now()]);
    $otherCheckEvent = Event::factory()->for($otherCheck)->create(['incident_id' => $removedIncident->id, 'notification_routed_at' => now()]);

    $removedCheck->delete();

    expect($checkEvent->fresh()->site_id)->toBe($keptSite->id)
        ->and($checkEvent->fresh()->check_id)->toBeNull()
        ->and($checkEvent->fresh()->incident_id)->toBeNull()
        ->and($survivingIncidentEvent->fresh()->site_id)->toBe($keptSite->id)
        ->and($survivingIncidentEvent->fresh()->check_id)->toBeNull()
        ->and($survivingIncidentEvent->fresh()->incident_id)->toBe($otherIncident->id)
        ->and($otherCheckEvent->fresh()->site_id)->toBe($keptSite->id)
        ->and($otherCheckEvent->fresh()->check_id)->toBe($otherCheck->id)
        ->and($otherCheckEvent->fresh()->incident_id)->toBeNull();
});
