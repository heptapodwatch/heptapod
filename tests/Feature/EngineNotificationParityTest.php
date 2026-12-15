<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\SendNotificationDelivery;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Events\Notifications\EngineDeliveryHandOff;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/*
 * The parity fixture of engine/crates/notify/tests/approved_payload_parity.rs: one alert approved for the engine through
 * the production hand-off on every channel, next to the request or mail the PHP send of the same delivery makes at the
 * same instant. The engine must build the same bytes from the stored payload. Ids are fixed so the fixture is stable;
 * a Pushover multipart boundary is random per send and pinned to a placeholder.
 */

const ENGINE_PARITY_BOUNDARY = 'heptapod-engine-parity-boundary';

/** @return array<string, array{array<string, mixed>, string, array<string, mixed>|string}> */
function engineParityChannels(): array
{
    return [
        'slack' => [['channel' => 'C123', 'token' => 'xoxb-parity-token'], 'https://slack.com/*', ['ok' => true, 'ts' => '123.456']],
        'slackWebhook' => [['url' => 'https://hooks.slack.example/services/T0/B0/parity-secret'], 'https://hooks.slack.example/*', 'ok'],
        'discord' => [['channel' => '123', 'token' => 'parity-bot-token'], 'https://discord.com/api/channels/*', ['id' => '321']],
        'discordWebhook' => [['url' => 'https://discord.com/api/webhooks/123456789/parity-secret'], 'https://discord.com/api/webhooks/*', ''],
        'googleChat' => [['url' => 'https://chat.googleapis.com/v1/spaces/AAA/messages?key=parity-key&token=parity-token'], 'https://chat.googleapis.com/*', []],
        'microsoftTeams' => [['url' => 'https://teams.example/workflows/parity-secret'], 'https://teams.example/*', ''],
        'ntfy' => [['server' => 'https://ntfy.example', 'topic' => 'parity-topic', 'token' => 'tk_parity'], 'https://ntfy.example*',
            ['id' => 'abc', 'event' => 'message', 'topic' => 'parity-topic']],
        'pushover' => [['user_key' => str_repeat('u', 30), 'token' => 'parity-app-token'], 'https://api.pushover.net/*', ['status' => 1, 'request' => '789']],
        'telegram' => [['chat_id' => '-100123', 'token' => '123:parity-bot'], 'https://api.telegram.org/*', ['ok' => true, 'result' => ['message_id' => 456]]],
        'webhook' => [['url' => 'https://receiver.example/hook?source=heptapod', 'secret' => 'parity-webhook-secret',
            'headers' => [['name' => 'X-Receiver-Token', 'value' => "\treceiver-parity-value "]]], 'https://receiver.example/*', ''],
    ];
}

/** @param array<string, mixed> $values */
function engineParityDestination(int $id, string $channel, array $values): NotificationDestination
{
    return NotificationDestination::factory()->create(['id' => $id, 'label' => 'Parity '.$channel, 'channel' => $channel, 'locale' => 'en',
        'config' => app(ChannelRegistry::class)->get($channel)->configSchema()->validateConfig($values)]);
}

/** Approves the delivery as the engine receives it, then gives the row back so the PHP send can claim it the same way. */
function engineParityApprove(Delivery $delivery): array
{
    app(EngineDeliveryHandOff::class)->handOff($delivery->id);
    $stored = DB::table('deliveries')->where('id', $delivery->id)->value('send_payload');
    expect($stored)->toBeString();
    DB::table('deliveries')->where('id', $delivery->id)->update(['state' => DeliveryState::Pending->value, 'claim_token' => null, 'lease_until' => null,
        'attempts' => 0, 'send_payload' => null]);

    return json_decode(Crypt::decryptString($stored), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array{method: string, url: string, headers: list<array{string, string}>, body: string} */
function engineParityRequest(Request $request): array
{
    $psr = $request->toPsrRequest();
    $body = $request->body();
    $headers = [];
    foreach ($psr->getHeaders() as $name => $values) {
        if (! in_array(strtolower($name), ['host', 'content-length', 'user-agent'], true)) {
            $headers[] = [$name, implode(', ', $values)];
        }
    }
    if (preg_match('/boundary=([0-9a-f]{40})/', $request->header('Content-Type')[0] ?? '', $boundary) === 1) {
        $body = str_replace($boundary[1], ENGINE_PARITY_BOUNDARY, $body);
        $headers = array_map(static fn (array $header): array => [$header[0], str_replace($boundary[1], ENGINE_PARITY_BOUNDARY, $header[1])], $headers);
    }

    return ['method' => $request->method(), 'url' => (string) $psr->getUri(), 'headers' => $headers, 'body' => $body];
}

it('approves for the engine exactly what the PHP send transmits, on every channel', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-30T09:15:00Z'));
    config(['app.url' => 'https://monitor.example.test']);
    URL::forceRootUrl('https://monitor.example.test');
    $settings = app(InstanceSettings::class);
    $settings->name = 'Parity Monitor';
    $settings->save();
    Http::preventStrayRequests();
    $channels = engineParityChannels();
    Http::fake(array_combine(array_column($channels, 1), array_map(static fn (array $channel) => Http::response($channel[2]), $channels)));
    // A real transport, so the PHP send counts as sent (the array mailer only logs).
    config(['mail.default' => 'smtp']);
    $transport = new ArrayTransport;
    Mail::mailer()->setSymfonyTransport($transport);

    $client = Client::factory()->create(['id' => 9101, 'name' => 'Parity client', 'timezone' => 'Europe/Berlin', 'accent_color' => '#336699']);
    $site = Site::factory()->for($client)->create(['id' => 9102, 'friendly_name' => 'Parity shop', 'url' => 'https://shop.parity.example/']);
    $check = Check::factory()->for($site)->create(['id' => 9103, 'type' => CheckKey::Uptime]);
    $incident = Incident::factory()->for($check)->create(['id' => 9104, 'site_id' => $site->id, 'opened_at' => now()->subMinutes(4),
        'first_failure_at' => now()->subMinutes(5), 'evidence' => ['summary' => 'causes.http', 'summary_params' => ['status' => 503],
            'evidence' => [], 'metrics' => null, 'error' => null, 'run_ended_at' => now()->subMinutes(4)->format('Y-m-d\TH:i:s.uP')]]);
    $event = Event::factory()->create(['id' => 9105, 'site_id' => $site->id, 'check_id' => $check->id, 'incident_id' => $incident->id,
        'type' => 'incident.opened', 'cause' => 'failed', 'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Failed,
        'notification_routed_at' => now()]);

    $requests = [];
    $id = 9200;
    foreach ($channels as $key => [$values]) {
        $delivery = Delivery::query()->create(['event_id' => $event->id, 'destination_id' => engineParityDestination(++$id, $key, $values)->id,
            'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);
        $payload = engineParityApprove($delivery);
        $before = count(Http::recorded());
        app(SendNotificationDelivery::class)($delivery->id);
        expect($delivery->refresh()->state)->toBe(DeliveryState::Sent, $key)->and(Http::recorded())->toHaveCount($before + 1);
        $requests[] = ['channel' => $key, 'payload' => $payload, 'request' => engineParityRequest(Http::recorded()[$before][0])];
    }

    $mailDelivery = Delivery::query()->create(['event_id' => $event->id, 'destination_id' => engineParityDestination(++$id, 'mail', ['email' => 'ops@parity.example'])->id,
        'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);
    $mailPayload = engineParityApprove($mailDelivery);
    app(SendNotificationDelivery::class)($mailDelivery->id);
    expect($mailDelivery->refresh()->state)->toBe(DeliveryState::Sent);
    $sent = $transport->messages()->sole()->getOriginalMessage();
    expect($sent)->toBeInstanceOf(Email::class);
    /** @var Email $sent */
    $mail = ['payload' => $mailPayload, 'subject' => $sent->getSubject(), 'to' => $sent->getTo()[0]->getAddress(),
        'from' => $sent->getFrom()[0]->toString(), 'text' => $sent->getTextBody(), 'html' => $sent->getHtmlBody(),
        'inline' => array_map(static fn (DataPart $part): string => $part->getContentId(), array_values(array_filter($sent->getAttachments(), static fn (DataPart $part): bool => $part->hasContentId())))];

    $fixture = ['timestamp' => now()->getTimestamp(), 'multipart_boundary' => ENGINE_PARITY_BOUNDARY, 'requests' => $requests, 'mail' => $mail];
    expect(json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n")->toMatchSnapshot();
});
