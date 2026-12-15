<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Channels\RenderedAlert;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\DeployAttributionData;
use Heptapod\Contracts\Notifications\AlertMessage;
use Heptapod\Contracts\Notifications\AlertNotification;
use Heptapod\Contracts\Notifications\AlertSeverity;
use Heptapod\Contracts\Notifications\ChannelRecipient;
use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Contracts\Notifications\DestinationConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The shared parity fixture of engine/crates/notify (tests/http_parity.rs): every HTTP channel sends every alert shape
 * through its real driver; the snapshot holds the rendered alert the engine receives and the request PHP sent. The
 * transport owns Host, Content-Length and User-Agent, so they are checked here and left out. A Pushover multipart
 * boundary is random per send and pinned to a placeholder.
 */

const PARITY_BOUNDARY = 'heptapod-parity-boundary';

/** @return array<string, array{array<string, mixed>, string, array<string, mixed>|string}> */
function parityChannels(): array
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
            'headers' => [['name' => 'X-Receiver-Token', 'value' => "\treceiver-parity-value "], ['name' => 'Authorization', 'value' => 'Basic cGFyaXR5']]],
            'https://receiver.example/*', ''],
    ];
}

/** @return array<string, array{AlertMessage, string, string, string}> message, locale, timezone, instance name */
function parityMessages(): array
{
    $since = CarbonImmutable::parse('2026-10-01T12:30:00Z');
    $alert = static fn (array $overrides = []): AlertMessage => new AlertMessage(...[
        'eventId' => 42, 'severity' => AlertSeverity::Down, 'titleKey' => 'notifications.down', 'titleParams' => ['site' => 'example.com'],
        'summaryKey' => 'notifications.failed', 'summaryParams' => ['site' => 'example.com'], 'siteId' => 7, 'siteLabel' => 'example.com',
        'siteUrl' => 'https://example.com', 'checkType' => 'uptime', 'since' => $since, 'downtimeSeconds' => null, 'cause' => 'failed',
        'link' => 'https://heptapod.example/incidents/42', ...$overrides,
    ]);
    $hostileLabel = 'Shop <b>&amp;</b> *bold* _x_ [L](https://evil.example) | ~ > # @everyone "q" \\ ';
    $hostileSummary = "![I](https://evil.example/i) <https://evil.example|T> & <!channel>\n- list\n1. item\x01";

    return [
        'failed' => [$alert(), 'en', 'UTC', 'Heptapod'],
        'recovered' => [$alert(['severity' => AlertSeverity::Recovered, 'titleKey' => 'notifications.recovered', 'downtimeSeconds' => 90061, 'cause' => null]),
            'de', 'Europe/Berlin', 'Betrieb & Überwachung'],
        'errored' => [$alert(['checkType' => 'domain', 'cause' => 'errored', 'link' => 'https://heptapod.example/sites/7']), 'en', 'America/New_York', 'Heptapod'],
        'hostile' => [$alert(['titleParams' => ['site' => $hostileLabel], 'summaryParams' => ['site' => $hostileSummary], 'siteLabel' => $hostileLabel,
            'siteUrl' => 'https://example.com/a (b)|c\\d e&f<g>?q=1#frag', 'link' => 'https://heptapod.example/incidents/42?a=1&b=(2)|x']), 'en', 'UTC', '<Ops> & *team*'],
        'oversized' => [$alert(['titleParams' => ['site' => str_repeat('🚨', 300)], 'summaryParams' => ['site' => str_repeat('🚨', 1100)],
            'siteLabel' => str_repeat('🚨', 300)]), 'en', 'UTC', 'Heptapod'],
        // Cuts inside escapes: Slack must not leave half an entity or link, Markdown escapes shift every byte budget.
        'oversized escapes' => [$alert(['titleParams' => ['site' => str_repeat('x&_', 200)], 'summaryParams' => ['site' => str_repeat("a&<*\n", 1300)],
            'siteLabel' => str_repeat('x&_', 200), 'siteUrl' => 'https://example.com/'.str_repeat('a&b', 700)]), 'en', 'UTC', 'Heptapod'],
        // Only the webhook bounds its summary at 16,000 bytes; the other channels cut far earlier.
        'oversized summary' => [$alert(['summaryParams' => ['site' => str_repeat('🚨', 4200)]]), 'en', 'UTC', 'Heptapod'],
        'long site url' => [$alert(['siteUrl' => 'https://example.com/'.str_repeat('p', 2028), 'severity' => AlertSeverity::Recovered,
            'titleKey' => 'notifications.recovered', 'downtimeSeconds' => 5, 'cause' => null]), 'en', 'UTC', 'Heptapod'],
        // The site link just misses the 2,000-byte Slack field with its prefix and falls back to the short label.
        'site url at the field limit' => [$alert(['siteUrl' => 'https://example.com/'.str_repeat('p', 1855)]), 'en', 'UTC', 'Heptapod'],
        'warning with context' => [$alert(['severity' => AlertSeverity::Warning, 'checkType' => 'performance', 'affectedChecks' => ['uptime', 'dns'],
            'recheckingChecks' => ['certificate_health'], 'maintenanceEnded' => true, 'downtimeSeconds' => 3600,
            'repositories' => [['url' => 'https://git.example/shop', 'label' => 'Shop'], ['url' => 'https://git.example/api', 'label' => null]],
            'presentation' => new CheckRunPresentationData([new CheckRunPresentationPartData('causes.http', ['status' => 503])],
                changes: [new CheckRunPresentationPartData('causes.http', ['status' => 502])], details: [new CheckRunPresentationPartData('causes.http', ['status' => 504])])]),
            'de', 'Asia/Kolkata', 'Heptapod'],
        'test without link' => [$alert(['isTest' => true, 'link' => null, 'siteId' => null, 'checkType' => null]), 'en', 'UTC', ''],
        'system issue' => [$alert(['titleKey' => 'system_mail.subject_open', 'titleParams' => ['title' => 'Backups are failing'], 'summaryKey' => 'system_mail.facts',
            'summaryParams' => [], 'siteId' => null, 'siteLabel' => 'Heptapod', 'siteUrl' => 'https://heptapod.example', 'checkType' => null, 'cause' => null,
            'link' => 'https://heptapod.example/system/health', 'systemFacts' => ['The last backup failed.', 'Disk: backups *primary*']]), 'de', 'Europe/Berlin', 'Heptapod'],
        'server issue' => [$alert(['titleKey' => 'system_mail.subject_open', 'titleParams' => ['title' => 'Server db-1 is unreachable'], 'summaryKey' => 'system_mail.facts',
            'summaryParams' => [], 'siteId' => null, 'siteLabel' => 'Heptapod', 'siteUrl' => 'https://heptapod.example', 'checkType' => null, 'cause' => null,
            'link' => 'https://heptapod.example/system/health', 'systemFacts' => ['db-1 stopped reporting.'], 'server' => ['id' => 3, 'name' => 'db-1', 'url' => null]]),
            'en', 'UTC', 'Heptapod'],
        // An outage that started during a deploy names it; a failed deploy has no check and links its site.
        'attributed to a deploy' => [$alert(['deploy' => new DeployAttributionData(5, 'a1b2c3', 3)]), 'de', 'Europe/Berlin', 'Heptapod'],
        'deploy failed' => [$alert(['titleKey' => 'deploys.alert.failed_title', 'titleParams' => ['site' => 'example.com', 'ref' => 'a1b2c3'],
            'summaryKey' => 'deploys.alert.failed_summary', 'summaryParams' => ['ref' => 'a1b2c3'], 'checkType' => null,
            'link' => 'https://heptapod.example/sites/7']), 'en', 'UTC', 'Heptapod'],
    ];
}

/** @return array{method: string, url: string, headers: list<array{string, string}>, body: string} */
function parityRequest(Request $request): array
{
    $psr = $request->toPsrRequest();
    $body = $request->body();
    $headers = [];
    foreach ($psr->getHeaders() as $name => $values) {
        $value = implode(', ', $values);
        match (strtolower($name)) {
            'host' => expect($value)->toBe($psr->getUri()->getHost()),
            'content-length' => expect($value)->toBe((string) strlen($body)),
            'user-agent' => null,
            default => $headers[] = [$name, $value],
        };
    }
    if (preg_match('/boundary=([0-9a-f]{40})/', $request->header('Content-Type')[0] ?? '', $boundary) === 1) {
        $body = str_replace($boundary[1], PARITY_BOUNDARY, $body);
        $headers = array_map(static fn (array $header): array => [$header[0], str_replace($boundary[1], PARITY_BOUNDARY, $header[1])], $headers);
    }

    return ['method' => $request->method(), 'url' => (string) $psr->getUri(), 'headers' => $headers, 'body' => $body];
}

it('exports every HTTP channel request with its rendered alert for the engine parity fixture', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-30T09:15:00Z'));
    Http::preventStrayRequests();
    $channels = parityChannels();
    Http::fake(array_combine(array_column($channels, 1), array_map(static fn (array $channel) => Http::response($channel[2]), $channels)));
    $registry = app(ChannelRegistry::class);
    $alerts = [];
    foreach (parityMessages() as $name => [$message, $locale, $timezone, $instanceName]) {
        // The webhook renders machine-readable values (check keys, ISO instants); every other channel renders for people.
        foreach (['human' => false, 'machine' => true] as $variant => $machineReadable) {
            $alerts[$name][$variant] = new RenderedAlert($message, $locale, $timezone, $instanceName, 'https://heptapod.example', $machineReadable)->export();
        }
    }
    $requests = [];
    foreach ($channels as $key => [$values]) {
        $channel = $registry->get($key);
        foreach (parityMessages() as $name => [$message, $locale, $timezone, $instanceName]) {
            if ($name === 'oversized summary' && $key !== 'webhook') {
                continue;
            }
            $config = new DestinationConfig(9, $locale, $channel->configSchema()->validateConfig($values), $timezone, $instanceName, 'https://heptapod.example');
            $idempotencyKey = $message->eventId.':9';
            $before = count(Http::recorded());
            $result = $channel->send(ChannelRecipient::forChannel($config), new AlertNotification($message, $idempotencyKey));
            expect($result->status)->toBe(DeliveryState::Sent, $key.' '.$name)->and(Http::recorded())->toHaveCount($before + 1);
            $requests[] = ['channel' => $key, 'alert' => $name, 'idempotency_key' => $idempotencyKey, 'request' => parityRequest(Http::recorded()[$before][0])];
        }
    }
    $fixture = ['destination_id' => 9, 'timestamp' => now()->getTimestamp(), 'multipart_boundary' => PARITY_BOUNDARY,
        'channels' => array_map(static fn (array $channel): array => $channel[0], $channels), 'alerts' => $alerts, 'requests' => $requests];

    expect(json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n")->toMatchSnapshot();
});
