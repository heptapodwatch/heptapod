<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\ClaimNotificationDelivery;
use Heptapod\Actions\CompleteNotificationDelivery;
use Heptapod\Actions\DispatchNotifications;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Events\Notifications\EngineDeliveryHandOff;
use Heptapod\Models\Delivery;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\SystemIssue;
use Heptapod\SystemHealth\SystemIssueKind;
use Heptapod\SystemHealth\SystemIssueMailer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * The production hand-off (EngineDeliveryHandOff) through the decide command: PHP claims, decides and stores the content
 * the engine sends; the engine's outcome (written here as engine/crates/db/src/deliveries.rs writes it) is completed by
 * the next decide run. System alerts are sent by PHP in the run itself.
 */

require_once __DIR__.'/../Support/NotificationChannels.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-30T09:15:00Z'));
    app()->instance(DeliveryHandOff::class, app(EngineDeliveryHandOff::class));
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/*' => Http::response('', 200)]);
});

function engineDecide(): void
{
    test()->artisan('heptapod:dispatch-notifications', ['--once' => true])->assertSuccessful();
}

/** A due, routed delivery of a site alert to a webhook channel. */
function engineDelivery(): Delivery
{
    $channel = notificationWebhook();
    $event = notificationIncidentEvent(['notification_routed_at' => now()]);

    return Delivery::query()->create(['event_id' => $event->id, 'destination_id' => $channel->id, 'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);
}

/** @return array<string, mixed> */
function enginePayload(Delivery $delivery): array
{
    $stored = DB::table('deliveries')->where('id', $delivery->id)->value('send_payload');
    expect($stored)->toBeString();

    return json_decode(Crypt::decryptString($stored), true, flags: JSON_THROW_ON_ERROR);
}

/** What the engine does with an approval: take it (clearing the payload, renewing the lease) and record its outcome. */
function engineSends(Delivery $delivery, string $status, ?string $reason = null, ?string $diagnosis = null): CarbonImmutable
{
    $at = CarbonImmutable::now('UTC');
    $taken = DB::table('deliveries')->where('id', $delivery->id)->where('state', 'sending')->whereNotNull('send_payload')
        ->update(['send_payload' => null, 'send_outcome' => json_encode(['status' => $status, 'reason' => $reason, 'diagnosis' => $diagnosis,
            'provider_message_id' => null, 'at' => $at->format('Y-m-d\TH:i:s.uP')], JSON_THROW_ON_ERROR),
            'lease_until' => $at->addSeconds(ClaimNotificationDelivery::LeaseSeconds)]);
    expect($taken)->toBe(1);

    return $at;
}

it('approves a due alert for the engine and completes its outcomes on the retry schedule of the transport time', function (): void {
    $delivery = engineDelivery();

    engineDecide();

    $delivery->refresh();
    $payload = enginePayload($delivery);
    expect($delivery->state)->toBe(DeliveryState::Sending)->and($delivery->attempts)->toBe(1)
        ->and($payload['transport'])->toBe('http')->and($payload['channel'])->toBe('webhook')
        ->and($payload['config']['url'])->toBe('https://receiver.test/alerts')
        ->and($payload['alert']['event_id'])->toBe($delivery->event_id)->and($payload['destination_id'])->toBe($delivery->destination_id);
    Http::assertNothingSent();

    // The transport failed at T; PHP completes it five seconds later. The retry counts from T.
    $failedAt = engineSends($delivery, 'failed', 'notifications.transport_failed', 'HTTP 503 — RequestException');
    $this->travel(5)->seconds();
    engineDecide();
    $delivery->refresh();
    expect($delivery->state)->toBe(DeliveryState::Failed)->and($delivery->send_outcome)->toBeNull()
        ->and($delivery->last_diagnosis)->toBe('HTTP 503 — RequestException')
        ->and($delivery->first_failed_at->equalTo($failedAt))->toBeTrue()
        ->and($delivery->next_attempt_at->equalTo($failedAt->addSeconds(60)))->toBeTrue()
        ->and(NotificationDestination::query()->findOrFail($delivery->destination_id)->failing_since?->equalTo($failedAt))->toBeTrue();

    $this->travel(60)->seconds();
    engineDecide();
    expect($delivery->refresh()->attempts)->toBe(2);
    $sentAt = engineSends($delivery, 'sent');
    $this->travel(3)->seconds();
    engineDecide();
    $delivery->refresh();
    expect($delivery->state)->toBe(DeliveryState::Sent)->and($delivery->sent_at->equalTo($sentAt))->toBeTrue()
        ->and(NotificationDestination::query()->findOrFail($delivery->destination_id)->failing_since)->toBeNull();
    Http::assertNothingSent();
});

it('gives up a failing alert a day after its first failure, counted at the transport time', function (): void {
    $delivery = engineDelivery();
    $delivery->update(['first_failed_at' => now()->subSeconds(CompleteNotificationDelivery::GiveUpAfterSeconds)->addSeconds(10), 'attempts' => 7]);
    engineDecide();
    $this->travel(10)->seconds();
    engineSends($delivery, 'failed', 'notifications.transport_failed', 'ConnectionException');
    engineDecide();

    expect($delivery->refresh()->suppressed)->toBeTrue()
        ->and($delivery->suppression_reason)->toBe(CompleteNotificationDelivery::GivenUpReason)
        ->and($delivery->state)->toBe(DeliveryState::Failed);
});

it('approves again without counting an attempt when the engine never took the approval before its lease ran out', function (): void {
    $delivery = engineDelivery();
    engineDecide();
    $firstClaim = $delivery->refresh()->claim_token;

    $this->travel(ClaimNotificationDelivery::LeaseSeconds + 1)->seconds();
    engineDecide();

    $delivery->refresh();
    expect($delivery->state)->toBe(DeliveryState::Sending)->and($delivery->attempts)->toBe(1)
        ->and($delivery->claim_token)->not->toBe($firstClaim)
        ->and(enginePayload($delivery)['alert']['event_id'])->toBe($delivery->event_id);
});

it('approves a delivery an older release left Sending under its worker\'s lease once that lease runs out', function (): void {
    // The upgrade stopped the former delivery worker mid-send: a claim with a lease and no payload.
    $delivery = engineDelivery();
    $delivery->update(['state' => DeliveryState::Sending, 'claim_token' => (string) Str::uuid(), 'lease_until' => now()->addSeconds(30), 'attempts' => 1]);
    engineDecide();
    expect(DB::table('deliveries')->where('id', $delivery->id)->value('send_payload'))->toBeNull();

    $this->travel(31)->seconds();
    engineDecide();

    $delivery->refresh();
    expect($delivery->state)->toBe(DeliveryState::Sending)->and($delivery->attempts)->toBe(2)
        ->and(enginePayload($delivery)['alert']['event_id'])->toBe($delivery->event_id);
});

it('never reclaims a send the engine made, however late PHP completes it', function (): void {
    $delivery = engineDelivery();
    engineDecide();
    engineSends($delivery, 'sent');
    $this->travel(ClaimNotificationDelivery::LeaseSeconds * 3)->seconds();

    expect(DispatchNotifications::due(CarbonImmutable::now('UTC'))->getQuery()->where('id', $delivery->id)->exists())->toBeFalse()
        ->and(app(ClaimNotificationDelivery::class)($delivery->id))->toBeNull()
        ->and($delivery->refresh()->attempts)->toBe(1);

    engineDecide();
    expect($delivery->refresh()->state)->toBe(DeliveryState::Sent)->and($delivery->attempts)->toBe(1);
});

it('drops an outcome whose claim was released meanwhile instead of completing another claim', function (): void {
    $delivery = engineDelivery();
    engineDecide();
    engineSends($delivery, 'sent');
    DB::table('deliveries')->where('id', $delivery->id)->update(['claim_token' => null]);

    engineDecide();

    $delivery->refresh();
    expect($delivery->send_outcome)->toBeNull()->and($delivery->state)->toBe(DeliveryState::Sending)->and($delivery->sent_at)->toBeNull();
});

it('sends System alerts in PHP within the decide run, never through the engine', function (): void {
    $channel = notificationWebhook();
    DB::table('notification_preferences')->where('destination_id', $channel->id)->where('category', NotificationCategory::System->value)->update(['mode' => 'immediate']);
    $issue = SystemIssue::query()->create(['kind' => SystemIssueKind::BackupFailed, 'scope' => '', 'opened_at' => now(),
        'details' => ['disk' => 'backups', 'failed_at' => now()->toIso8601String()]]);
    $event = app(SystemIssueMailer::class)->event($issue, 'system.issue_opened', now(), []);
    $delivery = Delivery::query()->create(['event_id' => $event->id, 'destination_id' => $channel->id, 'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);
    expect($delivery->category)->toBe(NotificationCategory::System);

    engineDecide();

    expect($delivery->refresh()->state)->toBe(DeliveryState::Sent)
        ->and(DB::table('deliveries')->where('id', $delivery->id)->value('send_payload'))->toBeNull();
    Http::assertSentCount(1);
});

it('refuses a resident decide run', function (): void {
    $this->artisan('heptapod:dispatch-notifications')->expectsOutputToContain('--once')->assertFailed();
});
