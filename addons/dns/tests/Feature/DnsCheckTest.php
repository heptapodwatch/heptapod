<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Support\ReviewOutcomes;
use Heptapod\Addons\Dns\DnsPersistence;
use Heptapod\Addons\Dns\ResetDnsBaseline;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Checks\Recording\TransactionalResultRecorder;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\ExternalNetworkException;
use Heptapod\Contracts\ExternalTimeoutException;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Event;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

/** @param array<string, mixed> $config */
function dnsCheck(array $config = [], string $host = 'example.com'): Check
{
    $site = Site::factory()->create(['url' => 'https://'.$host]);
    $schema = app(CheckRegistry::class)->get(CheckKey::Dns)->definition()->configSchema;

    return Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::Dns, 'config' => $schema->validateConfig($config)]);
}

/** Records the run of the claim $check already holds (an accept recheck), with the answers set by dnsReplies(). */
function dnsRecordClaim(Check $check): void
{
    $context = ClaimedRun::begin($check, CarbonImmutable::now('UTC'));
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        ReviewOutcomes::dns($context, 'example.com', dnsReplies(), ['ns.fixture.example'])));
}

/** Records one DNS run of $check as the engine records it, with the answers set by dnsReplies(). */
function dnsRun(Check $check): CheckRun
{
    $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        ReviewOutcomes::dns($context, 'example.com', dnsReplies(), ['ns.fixture.example'])));

    return $check->runs()->orderByDesc('ended_at')->orderByDesc('id')->firstOrFail();
}

/** @return array{host: string, ttl: int, class: string, type: string, ip: string} */
function dnsA(string $ip = '192.0.2.1', string $host = 'example.com', int $ttl = 300): array
{
    return ['host' => $host, 'ttl' => $ttl, 'class' => 'IN', 'type' => 'A', 'ip' => $ip];
}

/**
 * Sets the answers example.com's nameservers give the next DNS runs and returns the current ones.
 *
 * @param  list<array<string, int|string>>|null  $records
 * @return list<array<string, int|string>>
 */
function dnsReplies(?array $records = null): array
{
    static $answers = [];
    if ($records !== null) {
        $answers = $records;
    }

    return $answers;
}

it('records DNS changes once from accepted baselines while order and TTL do not change records', function (): void {
    $check = dnsCheck();
    dnsReplies([dnsA(), dnsA('192.0.2.2')]);

    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    expect(DB::table('dns_history_items')->count())->toBe(1);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(0);
    dnsReplies([dnsA('192.0.2.2', 'EXAMPLE.COM.', 1), dnsA('192.0.2.1', 'example.com', 999)]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    expect(DB::table('dns_history_items')->count())->toBe(1);

    dnsReplies([dnsA('192.0.2.2'), dnsA('192.0.2.3')]);
    $changed = dnsRun($check);
    expect($changed->result)->toBe(RunResult::Warning);
    expect(DB::table('dns_history_items')->orderByDesc('id')->value('diff_summary'))->toBe('A: +1 −1');
    $event = Event::query()->where('type', 'dns.records_changed')->sole();
    // The recorder adds the run identity and summary to every addon event payload.
    expect($event->payload)->toEqual(['changes' => ['A' => ['added' => [['host' => 'example.com', 'class' => 'IN', 'type' => 'A', 'ip' => '192.0.2.3']], 'removed' => [['host' => 'example.com', 'class' => 'IN', 'type' => 'A', 'ip' => '192.0.2.1']]]],
        'summary' => 'dns.changed', 'summary_params' => [], 'run_id' => $changed->id, 'run_ended_at' => $changed->ended_at->format('Y-m-d\TH:i:s.uP')]);
    dnsReplies([dnsA('192.0.2.3'), dnsA('192.0.2.4')]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(1);
    expect(DB::table('dns_history_items')->count())->toBe(3);
    dnsReplies([dnsA(), dnsA('192.0.2.2')]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    dnsReplies([dnsA('192.0.2.2'), dnsA('192.0.2.3')]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(2);
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now('UTC')->addSecond());
    dnsReplies([dnsA('192.0.2.4'), dnsA('192.0.2.5')]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(2);
});

it('accepts the current DNS observation with an audited actor and queues a real recheck', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $check = dnsCheck();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $member = User::factory()->create();
    $member->assignRole('Member');
    $url = '/sites/'.$check->site_id.'/checks/'.$check->id;
    dnsReplies([dnsA()]);
    $initial = dnsRun($check);
    expect(DB::table('dns_baselines')->where('check_id', $check->id)->value('run_id'))->toBe($initial->id)
        ->and(DB::table('dns_baselines')->where('check_id', $check->id)->value('accepted_at'))->toBeNull();
    dnsReplies([dnsA('192.0.2.2')]);
    $change = dnsRun($check);
    expect($change->result)->toBe(RunResult::Warning);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    dnsReplies([dnsA('192.0.2.3')]);
    $another = dnsRun($check);
    expect($another->result)->toBe(RunResult::Warning)
        ->and(DB::table('dns_baselines')->where('check_id', $check->id)->value('run_id'))->toBe($initial->id)
        ->and(DB::table('dns_history_items')->where('check_id', $check->id)->count())->toBe(3);
    $this->actingAs($member)->post($url.'/accept-dns', ['accepted_run_id' => $another->id])->assertForbidden();
    $this->actingAs($owner)->post('/sites/'.$check->site_id.'/checks/'.dnsCheck([], 'other.example.com')->id.'/accept-dns', ['accepted_run_id' => $another->id])->assertNotFound();
    $this->post($url.'/accept-dns')->assertSessionHasErrors('accepted_run_id');
    $this->post($url.'/accept-dns', ['accepted_run_id' => $change->id])->assertSessionHasErrors([
        'accepted_run_id' => __('There are newer DNS results — please review again.'),
    ]);
    expect(DB::table('dns_baselines')->where('check_id', $check->id)->value('run_id'))->toBe($initial->id)
        ->and(DB::table('activity_log')->where('event', 'dns.snapshot_accepted')->count())->toBe(0);
    $this->post($url.'/accept-dns', ['accepted_run_id' => $another->id])->assertRedirect($url);
    // Accepting requests a recheck: a claim the engine runs.
    expect($check->refresh()->claim_token)->not->toBeNull();
    $pending = $this->get($url)->assertOk()->inertiaProps()['history'];
    expect($this->get($url)->inertiaProps()['check']['pending_recheck'])->toBeTrue()
        ->and($pending['accepted_run_id'])->toBe($another->id)
        ->and($pending['accepted_at'])->toBe(now('UTC')->toIso8601String())
        ->and($pending['timeline'][0]['observed_at'])->toBe($another->ended_at->toIso8601String())
        ->and($pending['accepted_by'])->toBe($owner->name)
        ->and($pending['changes'])->toBe([])
        ->and(DB::table('activity_log')->where('event', 'dns.snapshot_accepted')->where('causer_id', $owner->id)->value('properties'))->toContain((string) $another->id);
    dnsRecordClaim($check);
    expect($check->refresh()->latest_run_result->value)->toBe('succeeded')
        ->and($this->get($url)->inertiaProps()['check']['pending_recheck'])->toBeFalse();

    dnsReplies([dnsA('192.0.2.4')]);
    $newChange = dnsRun($check);
    expect($newChange->result)->toBe(RunResult::Warning);
    $this->post($url.'/accept-dns', ['accepted_run_id' => $newChange->id])->assertRedirect($url);
    dnsReplies([dnsA('192.0.2.5')]);
    dnsRecordClaim($check);
    // Accepting starts a new warning episode, so a recheck that differs from the accepted records alerts again.
    expect($check->refresh()->latest_run_result->value)->toBe('warning')
        ->and(Event::query()->where('type', 'dns.records_changed')->count())->toBe(3);
});

it('does not accept a DNS snapshot when no observation or recheck slot exists', function (): void {
    $check = dnsCheck();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $url = '/sites/'.$check->site_id.'/checks/'.$check->id.'/accept-dns';
    $this->actingAs($owner)->post($url, ['accepted_run_id' => 1])->assertSessionHasErrors('check');
    expect(DB::table('dns_baselines')->where('check_id', $check->id)->count())->toBe(0);

    dnsReplies([dnsA()]);
    $initial = dnsRun($check);
    dnsReplies([dnsA('192.0.2.2')]);
    $change = dnsRun($check);
    $check->update(['enabled' => false]);
    $this->post($url, ['accepted_run_id' => $change->id])->assertSessionHasErrors('check');
    expect(DB::table('dns_baselines')->where('check_id', $check->id)->value('run_id'))->toBe($initial->id)
        ->and(DB::table('dns_baselines')->where('check_id', $check->id)->value('accepted_pending_recheck'))->toBeFalse()
        ->and(DB::table('activity_log')->where('event', 'dns.snapshot_accepted')->count())->toBe(0);
});

it('treats existing rolling baselines as accepted during schema upgrade', function (): void {
    $check = dnsCheck();
    dnsReplies([dnsA()]);
    $initial = dnsRun($check);
    $migration = require __DIR__.'/../../database/migrations/2026_10_04_120000_add_accepted_dns_baseline_metadata.php';
    $migration->down();
    $migration->up();

    expect(DB::table('dns_baselines')->where('check_id', $check->id)->value('run_id'))->toBe($initial->id)
        ->and(DB::table('dns_baselines')->where('check_id', $check->id)->value('accepted_pending_recheck'))->toBeFalse();
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    dnsReplies([dnsA('192.0.2.2')]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
});

it('keeps missing types failed until reset or an accepted ignored-type edit in auto-accept mode', function (): void {
    $check = dnsCheck(['accept_changes_automatically' => true]);
    dnsReplies([dnsA()]);
    dnsRun($check);
    $mx = ['host' => 'example.com', 'ttl' => 300, 'class' => 'IN', 'type' => 'MX', 'pri' => 10, 'target' => 'mail.example.com'];
    dnsReplies([dnsA(), $mx]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    dnsReplies([dnsA()]);
    expect(dnsRun($check)->result)->toBe(RunResult::Failed);
    expect(dnsRun($check)->result)->toBe(RunResult::Failed);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(2);

    $schema = app(CheckRegistry::class)->get(CheckKey::Dns)->definition()->configSchema;
    $check->update(['config' => $schema->validateConfig(['ignored_record_types' => ['MX'], 'accept_changes_automatically' => true])]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    $check->update(['config' => $schema->validateConfig(['accept_changes_automatically' => true])]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    dnsReplies([dnsA(), $mx]);
    dnsRun($check);
    dnsReplies([dnsA()]);
    expect(dnsRun($check)->result)->toBe(RunResult::Failed);
    app(ResetDnsBaseline::class)($check->id);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
});

it('applies baseline resets to the next poll even when a pre-reset observation finalizes later', function (): void {
    $check = dnsCheck();
    $mx = ['host' => 'example.com', 'ttl' => 300, 'class' => 'IN', 'type' => 'MX', 'pri' => 10, 'target' => 'mail.example.com'];
    dnsReplies([dnsA(), $mx]);
    dnsRun($check);
    dnsReplies([dnsA()]);
    $at = CarbonImmutable::now();
    $context = ClaimedRun::start($check, $at);
    $outcome = ReviewOutcomes::dns($context, 'example.com', dnsReplies(), ['ns.fixture.example']);
    expect($outcome->result)->toBe(RunResult::Failed)->and($outcome->events)->toHaveCount(1);

    app(ResetDnsBaseline::class)($check->id);
    $accepted = app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $at, CarbonImmutable::now(), $outcome));
    expect($accepted->accepted)->toBeTrue();
    // The in-flight outcome remains valid; reset affects the next evaluation, not this event.
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(1);
    $next = dnsRun($check);
    expect($next->result)->toBe(RunResult::Succeeded);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(1);
    $history = DB::table('dns_history_items')->where('run_id', $next->id)->sole();
    expect($history->initial)->toBeTrue()->and(json_decode($history->diff, true, flags: JSON_THROW_ON_ERROR))->toBe([]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    expect(DB::table('dns_history_items')->count())->toBe(2);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(1);
});

it('records resolver errors without removed events and retains the baseline across pruning', function (string $exception): void {
    $check = dnsCheck();
    dnsReplies([dnsA()]);
    $first = dnsRun($check);
    $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        new CheckOutcome(RunResult::Errored, 'causes.error', [], null, error: new CheckError($exception, 'DNS unavailable'))));
    $error = $check->runs()->orderByDesc('id')->firstOrFail();
    expect($error->result)->toBe(RunResult::Errored)->and($error->metrics)->toBeNull();
    expect(DB::table('dns_history_items')->count())->toBe(1);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(0);
    app(AddonHistoryRetention::class)->prune($first->ended_at->addSecond());
    dnsReplies([dnsA()]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    expect(DB::table('dns_history_items')->count())->toBe(0);
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addSecond());
    dnsReplies([dnsA('192.0.2.2')]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    $history = DB::table('dns_history_items')->sole();
    expect($history->initial)->toBeFalse()
        ->and(json_decode($history->diff, true, flags: JSON_THROW_ON_ERROR)['A']['added'][0]['ip'])->toBe('192.0.2.2')
        ->and(Event::query()->where('type', 'dns.records_changed')->count())->toBe(1);
})->with([ExternalTimeoutException::class, ExternalNetworkException::class]);

it('rejects a stale DNS observation without publishing its baseline or change event', function (): void {
    $check = dnsCheck();
    dnsReplies([dnsA()]);
    dnsRun($check);
    $old = app(DnsPersistence::class)->baseline($check->id);
    dnsReplies([dnsA('192.0.2.2')]);
    $at = CarbonImmutable::now();
    $context = new CheckContext($check->site_id, $check->id, (int) DB::scalar("SELECT nextval('check_runs_id_seq')"), (string) Str::uuid(), $check->site->url, $at, $at->addSeconds(120), [], []);
    $outcome = ReviewOutcomes::dns($context, 'example.com', dnsReplies(), ['ns.fixture.example']);
    $again = ReviewOutcomes::dns($context, 'example.com', dnsReplies(), ['ns.fixture.example']);
    expect($outcome->events)->toHaveCount(1)->and($again->events[0]->dedupeKey)->toBe($outcome->events[0]->dedupeKey);
    $check->update(['claim_token' => (string) Str::uuid(), 'active_run_id' => $context->runId, 'run_started_at' => $context->startedAt]);
    $accepted = app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $at, $at->addSecond(), $outcome));
    app(DnsPersistence::class)->discard($context->runId, $context->claimToken);
    expect($accepted->accepted)->toBeFalse();
    expect(app(DnsPersistence::class)->baseline($check->id))->toBe($old);
    expect(DB::table('dns_history_items')->count())->toBe(1);
    expect(Event::query()->where('type', 'dns.records_changed')->count())->toBe(0);
});

it('normalizes IPv6 text and bounds public TXT event content', function (): void {
    $check = dnsCheck();
    $ipv6 = ['host' => 'example.com', 'ttl' => 300, 'class' => 'IN', 'type' => 'AAAA', 'ipv6' => '2001:db8::1'];
    $txt = ['host' => 'example.com', 'ttl' => 300, 'class' => 'IN', 'type' => 'TXT', 'txt' => 'v=spf1 -all'];
    dnsReplies([dnsA(), $ipv6, $txt]);
    dnsRun($check);
    dnsReplies([dnsA(), [...$ipv6, 'ipv6' => '2001:0DB8:0000:0000:0000:0000:0000:0001'], $txt]);
    expect(dnsRun($check)->result)->toBe(RunResult::Succeeded);
    dnsReplies([dnsA(), $ipv6, [...$txt, 'txt' => str_repeat('x', 300)]]);
    expect(dnsRun($check)->result)->toBe(RunResult::Warning);
    $value = Event::query()->where('type', 'dns.records_changed')->sole()->payload['changes']['TXT']['added'][0]['txt'];
    expect(mb_strlen($value))->toBe(255)->and($value)->toEndWith('...');
    $row = DB::table('dns_history_items')->orderByDesc('id')->first();
    expect($row->dns_records)->toContain(str_repeat('x', 300));
});

it('rejects invalid DNS configuration at the schema boundary', function (array $config, string $field): void {
    try {
        dnsCheck($config);
        $this->fail('Invalid DNS config accepted');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('values.'.$field);
    }
})->with([
    [['ignored_record_types' => ['TYPO']], 'ignored_record_types.0'],
    [['extra_cnames' => ['https://example.com']], 'extra_cnames.0'],
    [['monitor_main_domain' => 'true'], 'monitor_main_domain'],
    [['check_nameservers_in_sync' => 1], 'check_nameservers_in_sync'],
]);
