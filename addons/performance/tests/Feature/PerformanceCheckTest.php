<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\BuildAlertMailContext;
use Heptapod\Actions\SendNotificationDelivery;
use Heptapod\Addons\Performance\PerformanceMetrics;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\AddonEvent;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\Mail\EvidenceBlock;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\SummaryParameters;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Enums\NotificationMode;
use Heptapod\Events\Notifications\NotificationEventTypes;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../../../tests/Support/NotificationChannels.php';
require_once __DIR__.'/../../../../tests/Support/ActivityFeed.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:30:00Z'));
    Http::preventStrayRequests();
    Http::fake();
});

it('rejects invalid performance settings at their exact field', function (array $config, string $field): void {
    try {
        app(CheckRegistry::class)->get(CheckKey::Performance)->definition()->configSchema->validateConfig($config);
        $this->fail('Invalid performance settings accepted.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe([$field]);
    }
})->with([
    [['threshold_in_ms' => -1], 'values.threshold_in_ms'],
    [['change_percentage' => -1], 'values.change_percentage'],
    [['recovery_margin_percentage' => 21], 'values.recovery_margin_percentage'],
    [['threshold_in_ms' => '2000'], 'values.threshold_in_ms'],
    [['slow_response_limit_in_ms' => 0], 'values.slow_response_limit_in_ms'],
    [['slow_share_percentage' => 101], 'values.slow_share_percentage'],
]);

it('loads performance translations in both locales with matching keys', function (): void {
    $en = json_decode(file_get_contents(__DIR__.'/../../lang/en.json'), true, flags: JSON_THROW_ON_ERROR);
    $de = json_decode(file_get_contents(__DIR__.'/../../lang/de.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($en))->toBe(array_keys($de));
    foreach (['en' => $en, 'de' => $de] as $locale => $keys) {
        app()->setLocale($locale);
        foreach ($keys as $key => $value) {
            expect(__($key))->toBe($value);
        }
    }
});

it('shows the slow uptime responses of the last 24 hours on the performance check page', function (): void {
    $site = Site::factory()->create();
    $uptime = Check::factory()->for($site)->create();
    $performance = Check::factory()->for($site)->create(['type' => CheckKey::Performance,
        'config' => app(CheckRegistry::class)->get(CheckKey::Performance)->definition()->configSchema->validateConfig(['slow_response_limit_in_ms' => 3000])]);
    $samples = [[1, 0.4], [2, 0.6], [5 * 60, 3.5], [23 * 60, 9.25], [10, 3.0], [20, 4.0], [21, 4.0], [22, 4.0], [23, 4.0], [24, 4.0], [25 * 60, 12.0]];
    foreach ($samples as [$minutesAgo, $seconds]) {
        $endedAt = CarbonImmutable::now()->subMinutes($minutesAgo);
        CheckRun::factory()->for($uptime)->create(['started_at' => $endedAt->subSecond(), 'ended_at' => $endedAt, 'metrics' => ['total_time_in_seconds' => $seconds]]);
    }
    // A failed run and another site's run are no samples.
    CheckRun::factory()->for($uptime)->create(['result' => RunResult::Failed, 'started_at' => now()->subMinutes(3)->subSecond(), 'ended_at' => now()->subMinutes(3), 'metrics' => ['total_time_in_seconds' => 30.0]]);
    CheckRun::factory()->create(['started_at' => now()->subMinutes(4)->subSecond(), 'ended_at' => now()->subMinutes(4), 'metrics' => ['total_time_in_seconds' => 30.0]]);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    $this->actingAs($owner)->get('/sites/'.$site->id.'/checks/'.$performance->id)->assertInertia(fn (Assert $page): Assert => $page
        ->where('performance_slow_responses', ['limit_ms' => 3000, 'sample_count' => 10, 'slow_count' => 7, 'slowest' => [
            ['time' => '2026-10-04T13:30:00+00:00', 'ms' => 9250], ['time' => '2026-10-05T12:10:00+00:00', 'ms' => 4000],
            ['time' => '2026-10-05T12:09:00+00:00', 'ms' => 4000], ['time' => '2026-10-05T12:08:00+00:00', 'ms' => 4000],
            ['time' => '2026-10-05T12:07:00+00:00', 'ms' => 4000],
        ]]));
    $this->actingAs($owner)->get('/sites/'.$site->id.'/checks/'.$uptime->id)->assertInertia(fn (Assert $page): Assert => $page
        ->where('performance_slow_responses', null));
});

/**
 * Records one performance run as the engine records it.
 *
 * @param  array<string, int|float>  $params
 * @param  list<AddonEvent>  $events
 */
function recordPerformanceRun(Check $check, RunResult $result, string $summary, array $params, array $events = []): CheckRun
{
    $claim = ClaimedRun::start($check->refresh(), now()->subSecond());
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $claim->claimToken, $claim->startedAt, now(), new CheckOutcome($result, $summary, $params,
        new PerformanceMetrics((float) $params['average'], null, null, 20, 0), events: $events)));

    return CheckRun::query()->where('check_id', $check->id)->latest('id')->firstOrFail();
}

it('labels a run in the check history with its average or its slow share', function (RunResult $result, string $summary, array $params, string $locale, string $label): void {
    $run = recordPerformanceRun(Check::factory()->create(['type' => CheckKey::Performance]), $result, $summary, $params);
    $history = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run)->history_label;

    expect(__($history->key, SummaryParameters::localizedMeasurements($history->params, $locale), $locale))->toBe($label);
})->with([
    'average' => [RunResult::Succeeded, 'performance.succeeded', ['average' => 2000], 'en', 'Average 2,000 ms'],
    'slow share' => [RunResult::Warning, 'performance.slow_responses', ['average' => 1325, 'slow_count' => 3, 'sample_count' => 20, 'slow_limit' => 5000], 'en', '3 of 20 responses over 5,000 ms'],
    'slow share recovery band' => [RunResult::Warning, 'performance.slow_responses_recovery_band',
        ['average' => 1285.71, 'slow_count' => 3, 'sample_count' => 21, 'slow_limit' => 5000, 'recovery_share' => 14.25], 'de', '3 von 21 über 5.000 ms · Entwarnung unter 14,25 %'],
]);

it('says in the warning mail that responses were slow', function (): void {
    $transport = new ArrayTransport;
    Mail::mailer()->setSymfonyTransport($transport);
    $check = Check::factory()->create(['type' => CheckKey::Performance]);
    recordPerformanceRun($check, RunResult::Succeeded, 'performance.succeeded', ['average' => 500]);
    $this->travel(1)->minutes();
    recordPerformanceRun($check, RunResult::Warning, 'performance.slow_responses', ['average' => 1325, 'slow_count' => 3, 'sample_count' => 20, 'slow_limit' => 5000]);
    $warning = Event::query()->where('check_id', $check->id)->where('to_result', CheckResult::Warning)->sole();
    $mail = NotificationDestination::factory()->create(['channel' => 'mail', 'locale' => 'en',
        'config' => app(ChannelRegistry::class)->get('mail')->configSchema()->validateConfig(['email' => 'ops@performance.example'])]);
    $delivery = Delivery::query()->create(['event_id' => $warning->id, 'destination_id' => $mail->id, 'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);

    app(SendNotificationDelivery::class)($delivery->id);

    $message = $transport->messages()->sole()->getOriginalMessage();
    expect($message->getSubject())->toContain('3 of 20 responses over 5,000 ms')
        ->and($message->getTextBody())->toContain('3 of 20 responses took longer than 5,000 ms (average 1,325 ms).')
        ->and($message->getTextBody())->not->toContain('median');
});

it('notes a speed-up as a Changes event that reaches only channels that turned Changes on', function (): void {
    $default = NotificationDestination::factory()->create();
    $immediate = notificationRoute(NotificationDestination::factory()->create(), [NotificationCategory::Changes]);
    $digest = notificationRoute(NotificationDestination::factory()->create(), [NotificationCategory::Changes], NotificationMode::Digest);
    $check = Check::factory()->create(['type' => CheckKey::Performance]);
    $improvement = ['baseline' => 2000, 'median' => 300, 'change_percentage' => -85];
    recordPerformanceRun($check, RunResult::Succeeded, 'performance.succeeded', ['average' => 300],
        [new AddonEvent('performance.improved', 'performance:'.$check->id.':speed-up', 1, $improvement, presentationParams: $improvement)]);
    $event = Event::query()->where('check_id', $check->id)->where('type', 'performance.improved')->sole();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    dispatchNotifications();

    expect($event->to_result)->toBe(CheckResult::Succeeded)
        ->and($event->incident_id)->toBeNull()
        ->and(activityFeed($owner)[0])->toMatchArray(['event_id' => $event->id, 'event_type' => 'performance.improved', 'display_headline' => 'Got faster: 2 s → 0.3 s (-85%).'])
        ->and(NotificationCategory::of($event))->toBe(NotificationCategory::Changes)
        ->and(Delivery::query()->where('event_id', $event->id)->where('suppressed', false)->orderBy('destination_id')->pluck('destination_id')->all())
        ->toBe([$immediate->id, $digest->id])
        ->and(Delivery::query()->where('destination_id', $default->id)->exists())->toBeFalse();
});

it('names the median and the recovery bound in the recovery mail', function (): void {
    $check = Check::factory()->create(['type' => CheckKey::Performance]);
    recordPerformanceRun($check, RunResult::Warning, 'performance.median_above_configured_range',
        ['average' => 800, 'median' => 800, 'baseline' => 500, 'p90' => 500, 'delta' => 300, 'minimum_increase' => 50, 'relative_threshold' => 750]);
    $this->travel(1)->minutes();
    $run = recordPerformanceRun($check, RunResult::Succeeded, 'performance.recovered_below', ['average' => 700, 'median' => 700, 'recovery_below' => 712.5]);
    $recovery = Event::query()->where('check_id', $check->id)->where('type', 'check.result_changed')->where('from_result', CheckResult::Warning)->sole();
    // Without the retained run the mail names only the event's own facts.
    $run->delete();

    $context = app(BuildAlertMailContext::class)($recovery, app(NotificationEventTypes::class)->severity($recovery), [], [], NotificationDestination::factory()->create());

    $facts = array_values(array_filter($context?->blocks ?? [], static fn (EvidenceBlock $block): bool => $block instanceof FactsBlock));
    expect($facts)->toHaveCount(1)
        ->and(array_map(static fn (array $row): array => [$row['label'], $row['value']->text], $facts[0]->rows))->toBe([['60-min median', '700 ms'], ['Recovers below', '712 ms']]);
});
