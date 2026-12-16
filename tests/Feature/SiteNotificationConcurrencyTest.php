<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\PlanNotificationEvent;
use Heptapod\Contracts\CheckResult;
use Heptapod\Models\Check;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceProcess;

it('serializes two digest ticks on the same slot', function (string $scenario): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T00:30:00Z'));
    $check = Check::factory()->create();
    $site = $check->site;
    $client = $site->client;
    $destination = NotificationDestination::factory()->create();
    DB::table('notification_preferences')->where('destination_id', $destination->id)->where('category', 'warning')->update(['mode' => 'digest']);
    $check->update(['latest_run_result' => CheckResult::Warning]);
    $event = Event::factory()->create(['site_id' => $site->id, 'check_id' => $check->id,
        'type' => 'check.result_changed', 'to_result' => CheckResult::Warning,
        'cause' => 'failed']);
    app(PlanNotificationEvent::class)($event->id);
    $delivery = Delivery::query()->where('event_id', $event->id)->sole();
    $gate = random_int(100000, 900000000);
    $name = 'notify_race_'.$gate;
    DB::unprepared("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN
        IF NEW.type = 'notification.digest' AND NEW.payload->'delivery_ids' @> '[{$delivery->id}]'::jsonb THEN
            PERFORM pg_advisory_xact_lock({$gate}); END IF; RETURN NEW; END \$\$;
        CREATE TRIGGER {$name} BEFORE INSERT ON events FOR EACH ROW EXECUTE FUNCTION {$name}()");
    DB::select('SELECT pg_advisory_lock(?)', [$gate]);
    $locked = true;
    DB::commit();
    $script = <<<'PHP'
        Carbon\CarbonImmutable::setTestNow('2026-10-05T08:00:00Z');
        Illuminate\Support\Facades\DB::statement("SET application_name = '".getenv('NOTIFY_CONNECTION')."'");
        app(Heptapod\Actions\EmitNotificationDigests::class)();
        echo 'done';
        PHP;
    $processes = [];
    try {
        foreach (['first', 'second'] as $index) {
            $process = RaceProcess::php($script, ['NOTIFY_CONNECTION' => $name.'_'.$index]);
            $process->start();
            $processes[] = $process;
            expect(RaceProcess::await(fn (): bool => RaceProcess::waitsOnLock($name.'_'.$index), $process))->toBeTrue(RaceProcess::output($process));
        }
        DB::select('SELECT pg_advisory_unlock(?)', [$gate]);
        $locked = false;
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
        }
        expect(Event::query()->where('type', 'notification.digest')->whereIn('id', DB::table('deliveries')->where('destination_id', $destination->id)->pluck('event_id'))->count())->toBe(1);
    } finally {
        if ($locked) {
            DB::select('SELECT pg_advisory_unlock(?)', [$gate]);
        }
        foreach ($processes as $process) {
            $process->stop(1);
        }
        DB::unprepared("DROP TRIGGER {$name} ON events; DROP FUNCTION {$name}()");
        DB::table('deliveries')->where('id', $delivery->id)->update(['digest_event_id' => null]);
        Event::query()->where('type', 'notification.digest')->whereIn('id', DB::table('deliveries')->where('destination_id', $destination->id)->pluck('event_id'))->delete();
        DB::table('deliveries')->where('destination_id', $destination->id)->delete();
        $event->delete();
        $check->delete();
        $site->delete();
        $client->delete();
        $destination->delete();
        DB::beginTransaction();
    }
})->with(['digest']);
