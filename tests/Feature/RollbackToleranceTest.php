<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\RunPhase;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

// The previous release must read every row the next one writes: each case stores a value only a newer release knows.

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T10:00:00Z'));
    $this->withoutVite();
    Http::preventStrayRequests();
});

it('keeps every page working for Owners while a system issue of an unknown kind is open', function (): void {
    $owner = User::factory()->owner()->create();
    DispatcherHeartbeat::query()->create(['id' => '00000000-0000-0000-0000-000000000099', 'last_seen_at' => now()]);
    SystemIssue::query()->create(['kind' => 'mail_log_only', 'scope' => '', 'details' => ['mailer' => 'log'], 'opened_at' => now()]);
    DB::table('system_issues')->insert(['kind' => 'future_kind', 'scope' => '', 'details' => '{}', 'opened_at' => now()]);

    $this->actingAs($owner)->get(route('sites.index'))->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->has('overallHealth.causes', 1)->where('overallHealth.causes.0.title_key', 'Email delivery is not configured'));
    $this->get(route('system.health'))->assertOk();
});

it('renders the login page and the Owner pages with instance settings of an unknown option', function (): void {
    DB::table('settings')->where('group', 'instance')->where('name', 'mail_design')->update(['payload' => json_encode('future_design')]);
    DB::table('settings')->where('group', 'instance')->where('name', 'alert_reminders')->update(['payload' => json_encode('future_reminders')]);

    $this->get(route('login'))->assertOk();
    $this->actingAs(User::factory()->owner()->create())->get(route('settings.alerts.edit'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('saved.alert_reminders', 'standard'));
});

// sites.alert_reminders has a CHECK constraint: a new option ships with a migration, which rollback.sh detects.
it('lists and shows a site whose icon backing is unknown', function (): void {
    $owner = User::factory()->owner()->create();
    $site = Site::factory()->create();
    DB::table('sites')->where('id', $site->id)->update(['icon_backing' => 'future-backing']);

    $this->actingAs($owner)->get(route('sites.index'))->assertOk();
    $this->get(route('sites.show', $site))->assertOk();
});

it('shows notification settings when a channel default holds an unknown mode', function (): void {
    $owner = User::factory()->owner()->create();
    $channel = NotificationDestination::factory()->create();
    DB::table('notification_destinations')->where('id', $channel->id)->update(['default_preferences' => json_encode(['outage' => 'future_mode'])]);

    $this->actingAs($owner)->getJson(route('settings.notifications.team.data'))->assertOk();
});

it('constrains attempt phases and origins to exactly the cases this release decodes', function (string $constraint, string $enum): void {
    $definition = DB::scalar('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$constraint]);
    expect($definition)->toBeString();
    preg_match_all("/'([a-z_]+)'/", $definition, $values);

    expect(collect($values[1])->sort()->values()->all())->toBe(collect($enum::cases())->pluck('value')->sort()->values()->all());
})->with([
    'phase' => ['check_run_attempts_phase_check', RunPhase::class],
    'origin' => ['check_run_attempts_origin_check', RunOrigin::class],
]);

it('presents a retained run of a newer release on the site page instead of failing it', function (CheckKey $type, RunResult $result, string $summary, array $params, array $metrics, array $evidence, string $headline): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create(['type' => $type]);
    $run = CheckRun::factory()->for($check)->create(['check_type' => $type, 'result' => $result, 'summary' => $summary, 'summary_params' => $params, 'metrics' => $metrics, 'evidence' => $evidence]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at, 'summary' => $summary, 'summary_params' => $params]);

    $strip = collect($this->actingAs($owner)->get(route('sites.show', $check->site_id))->assertOk()->inertiaProps()['site']['checks'])->firstWhere('key', $type->value);

    expect($strip['presentation']['parts'][0]['key'])->toBe($headline);
})->with([
    'domain metric key' => [CheckKey::Domain, RunResult::Succeeded, 'domain.valid', [],
        ['expires_at' => '2027-03-01T00:00:00+00:00', 'not_supported_reason' => null, 'newer_metric' => 1], [], 'checks.presentation.domain_valid_until'],
    'broken links metric key' => [CheckKey::BrokenLinks, RunResult::Failed, 'broken_links.found', [],
        ['total' => 3, 'internal' => 2, 'external' => 1, 'broken_internal' => 1, 'broken_external' => 0, 'mixed_content' => 0, 'newer_metric' => 1], [], 'broken_links.presentation.internal'],
    'TLS reason' => [CheckKey::CertificateHealth, RunResult::Failed, 'causes.tls.newer_reason', [], [], [], 'causes.tls.newer_reason'],
    'DNS record and issue types' => [CheckKey::Dns, RunResult::Failed, 'dns.issues_found', [], [], ['dns_records' => [], 'raw_dns_records' => [], 'normalized_records' => [], 'authoritative_nameservers' => [],
        'issues' => [['type' => 'dns.issue.newer_issue', 'host' => 'example.test', 'record_type' => null], ['type' => 'dns.issue.records_missing', 'host' => 'example.test', 'record_type' => 'HTTPS']]], 'dns.issue.records_missing'],
    'Lighthouse failure stage' => [CheckKey::Lighthouse, RunResult::Errored, 'lighthouse.cause.browser_crashed', ['stage' => 'newer_stage'], [], [], 'lighthouse.cause.browser_crashed'],
]);

it('saves check and channel settings whose stored config carries a key only a newer release writes', function (): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create(['type' => CheckKey::Uptime, 'config' => app(CheckRegistry::class)->get(CheckKey::Uptime)->definition()->configSchema->validateConfig([])]);
    DB::table('checks')->where('id', $check->id)->update(['config' => json_encode(['newer_release_key' => true])]);
    $channel = NotificationDestination::factory()->create(['channel' => 'ntfy',
        'config' => app(ChannelRegistry::class)->get('ntfy')->configSchema()->validateConfig(['server' => 'https://ntfy.example', 'topic' => 'alerts'])]);
    $config = json_decode(DB::table('notification_destinations')->where('id', $channel->id)->value('config'), true, flags: JSON_THROW_ON_ERROR);
    DB::table('notification_destinations')->where('id', $channel->id)->update(['config' => json_encode([...$config, 'newer_release_key' => true])]);

    $this->actingAs($owner)->patch(route('sites.checks.update', ['site' => $check->site_id, 'check' => $check->id]), ['timeout' => 20])->assertSessionHasNoErrors();
    $this->patchJson(route('notification-channels.update', $channel), ['config' => ['topic' => 'other']])->assertOk();

    expect($check->refresh()->config)->toBe(['timeout' => 20])
        ->and($channel->refresh()->destinationConfig()->values())->toMatchArray(['topic' => 'other'])->not->toHaveKey('newer_release_key');
});
