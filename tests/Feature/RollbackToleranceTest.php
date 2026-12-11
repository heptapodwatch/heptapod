<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\RunPhase;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\ValidatedConfig;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Testing\FailingCacheStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Spatie\LaravelSettings\Events\SettingsSaved;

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

    $this->actingAs($owner)->get(route('sites.index'))->assertOk();
    $this->get(route('status'))->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->has('system', 1)->where('system.0.title_key', 'Email delivery is not configured')->where('overallHealth.mark.system_issues', 1));
    $this->get(route('system.health'))->assertOk();
});

it('renders the login page and the Owner pages with instance settings of an unknown option', function (): void {
    DB::table('settings')->where('group', 'instance')->where('name', 'mail_design')->update(['payload' => json_encode('future_design')]);
    DB::table('settings')->where('group', 'instance')->where('name', 'alert_reminders')->update(['payload' => json_encode('future_reminders')]);

    $this->get(route('login'))->assertOk();
    $this->actingAs(User::factory()->owner()->create())->get(route('settings.alerts.edit'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('sensitivity.saved.alert_reminders', 'standard'));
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
    'Lighthouse category' => [CheckKey::Lighthouse, RunResult::Warning, 'lighthouse.warning', [], [], ['issues' => [
        ['category' => 'newer_category', 'actualScore' => 50, 'notificationThreshold' => 90], ['category' => 'seo', 'actualScore' => 70, 'notificationThreshold' => 80]], 'score_drops' => []],
        'lighthouse.presentation.below'],
    'Lighthouse numeric category' => [CheckKey::Lighthouse, RunResult::Warning, 'lighthouse.warning', [], [], ['issues' => [
        ['category' => '7', 'actualScore' => 50, 'notificationThreshold' => 90], ['category' => 'seo', 'actualScore' => 70, 'notificationThreshold' => 80]], 'score_drops' => []],
        'lighthouse.presentation.below'],
    'mixed content metric key' => [CheckKey::MixedContent, RunResult::Failed, 'mixed_content.found', [],
        ['total' => 3, 'internal' => 3, 'external' => 0, 'broken_internal' => 0, 'broken_external' => 0, 'mixed_content' => 2, 'newer_metric' => 1],
        ['finding_ids' => [], 'truncated' => false, 'unchecked_count' => 0, 'discovery_complete' => true, 'crawl_truncated' => false, 'page_cap' => 500,
            'observed_pages' => 1, 'observed_urls' => 3, 'discovered_urls' => 3, 'not_verifiable_count' => 1], 'mixed_content.presentation.resources'],
]);

// A newer release's save writes these rows; the cast takes any ValidatedConfig, so the test stores unknown keys and options as it would.
it('keeps stored check settings a newer release wrote when this release saves other fields', function (): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create(['type' => CheckKey::Sitemap,
        'config' => new ValidatedConfig(['speed' => 'newer_speed', 'newer_release_key' => ['nested' => true]], ['newer_secret' => 'kept-secret-value'])]);

    $this->actingAs($owner)->patch(route('sites.checks.update', ['site' => $check->site_id, 'check' => $check->id]), ['urls_per_run' => '100'])->assertSessionHasNoErrors();

    $check->refresh();
    expect(json_decode(json_encode($check->config, JSON_THROW_ON_ERROR), true))->toEqual(['speed' => 'newer_speed', 'newer_release_key' => ['nested' => true], 'urls_per_run' => '100'])
        ->and($check->executionConfig()['newer_secret'])->toBe('kept-secret-value');
    // An edit of the field itself is validated strictly and replaces the stored option.
    $this->patch(route('sites.checks.update', ['site' => $check->site_id, 'check' => $check->id]), ['speed' => 'newer_speed'])->assertSessionHasErrors('values.speed');
    $this->patch(route('sites.checks.update', ['site' => $check->site_id, 'check' => $check->id]), ['speed' => 'fast'])->assertSessionHasNoErrors();
    expect($check->refresh()->config['speed'])->toBe('fast');
});

it('keeps stored channel settings a newer release wrote, and refuses a new target that would carry its unknown secret along', function (): void {
    $owner = User::factory()->owner()->create();
    $channel = NotificationDestination::factory()->create(['channel' => 'ntfy',
        'config' => new ValidatedConfig(['server' => 'https://ntfy.example', 'topic' => 'alerts', 'newer_release_key' => true], ['newer_secret' => 'kept-secret-value'])]);

    $this->actingAs($owner)->patchJson(route('notification-channels.update', $channel), ['config' => ['topic' => 'other']])->assertOk();

    expect($channel->refresh()->destinationConfig()->values())->toMatchArray(['server' => 'https://ntfy.example', 'topic' => 'other', 'newer_release_key' => true, 'newer_secret' => 'kept-secret-value']);
    $this->patchJson(route('notification-channels.update', $channel), ['config' => ['server' => 'https://elsewhere.example']])
        ->assertUnprocessable()->assertJsonValidationErrors(['config.newer_secret']);
    expect($channel->refresh()->destinationConfig()->values()['server'])->toBe('https://ntfy.example');
});

it('validates only the fields a PATCH sets, so stored nested values a newer release wrote pass through raw', function (): void {
    $owner = User::factory()->owner()->create();
    $headers = [['name' => 'X-Cache', 'condition' => 'newer condition', 'value' => 'hit']];
    $check = Check::factory()->create(['type' => CheckKey::Uptime, 'config' => new ValidatedConfig(['expected_response_headers' => $headers], [])]);
    $channel = NotificationDestination::factory()->create(['channel' => 'webhook', 'config' => new ValidatedConfig(
        ['url' => 'https://hooks.example.test/in', 'headers' => [['name' => 'X-Key']]],
        ['secret' => str_repeat('s', 32), 'headers' => [['value' => 'header-secret-value', 'newer_member' => 'nested-secret-value']]])]);
    $update = route('sites.checks.update', ['site' => $check->site_id, 'check' => $check->id]);

    $this->actingAs($owner)->patch($update, ['look_for_string' => 'ok'])->assertSessionHasNoErrors();
    $this->patchJson(route('notification-channels.update', $channel), ['config' => ['allow_insecure_http' => false]])->assertOk();

    expect(json_decode(json_encode($check->refresh()->config, JSON_THROW_ON_ERROR), true))->toEqual(['expected_response_headers' => $headers, 'look_for_string' => 'ok'])
        ->and($channel->refresh()->destinationConfig()->values()['headers'])->toBe([['name' => 'X-Key', 'value' => 'header-secret-value', 'newer_member' => 'nested-secret-value']]);
    // What the PATCH sets is still validated strictly.
    $this->patch($update, ['http_verb' => 'BREW'])->assertSessionHasErrors('values.http_verb');
    $this->patchJson(route('notification-channels.update', $channel), ['config' => ['allow_insecure_http' => 'yes']])->assertUnprocessable();
});

it('reports the stored value of a locked setting a save could not write', function (): void {
    $settings = app(InstanceSettings::class);
    $before = $settings->name;
    $settings->lock('name');
    $saved = null;
    Event::listen(SettingsSaved::class, static function (SettingsSaved $event) use (&$saved): void {
        $saved = $event->settings->toArray()['name'];
    });

    $this->actingAs(User::factory()->owner()->create())->patch('/settings/instance', ['name' => 'Renamed']);

    expect($saved)->toBe($before)
        ->and(DB::table('settings')->where('group', 'instance')->where('name', 'name')->value('payload'))->toBe(json_encode($before));
});

it('keeps instance settings a newer release stored when this release saves another setting', function (): void {
    DB::table('settings')->where('group', 'instance')->where('name', 'mail_design')->update(['payload' => json_encode('future_design')]);
    DB::table('settings')->where('group', 'instance')->where('name', 'alert_reminders')->update(['payload' => json_encode('future_reminders')]);
    $stored = static fn (): array => DB::table('settings')->where('group', 'instance')->whereIn('name', ['mail_design', 'alert_reminders'])->orderBy('name')->pluck('payload', 'name')->all();
    $before = $stored();

    $this->actingAs(User::factory()->owner()->create())->patch('/settings/instance', ['name' => 'Renamed'])->assertSessionHasNoErrors();

    expect(DB::table('settings')->where('group', 'instance')->where('name', 'name')->value('payload'))->toBe(json_encode('Renamed'))
        ->and($stored())->toBe($before);
    $this->patch('/settings/instance', ['name' => 'Renamed', 'mail_design' => 'plain'])->assertSessionHasNoErrors();
    expect($stored()['mail_design'])->toBe(json_encode('plain'))->and($stored()['alert_reminders'])->toBe($before['alert_reminders']);
});

it('warns once a day per field about unknown stored values, without the value, and still answers when the cache fails', function (): void {
    $owner = User::factory()->owner()->create();
    foreach (['future-one', 'future-two'] as $backing) {
        DB::table('sites')->where('id', Site::factory()->create()->id)->update(['icon_backing' => $backing]);
    }
    $log = new TestHandler;
    Log::getLogger()->pushHandler($log);

    $this->actingAs($owner)->get(route('sites.index'))->assertOk();
    $this->get(route('sites.index'))->assertOk();

    $warnings = array_values(array_filter($log->getRecords(), static fn (LogRecord $record): bool => ($record->context['field'] ?? null) === 'sites.icon_backing'));
    expect($warnings)->toHaveCount(1)
        ->and(json_encode($warnings[0]->context, JSON_THROW_ON_ERROR))->not->toContain('future-');
    // A cache that is down costs the warning, never the page.
    Cache::extend('failing', static fn (): Repository => Cache::repository(new FailingCacheStore));
    config(['cache.stores.failing' => ['driver' => 'failing'], 'cache.default' => 'failing']);
    $this->get(route('sites.index'))->assertOk();
});
