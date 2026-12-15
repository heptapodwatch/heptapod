<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\Recording\Staging\LighthouseStaging;

require_once __DIR__.'/../Pest.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

it('rejects invalid Lighthouse configuration at the schema boundary', function (array $config): void {
    expect(fn () => app(CheckRegistry::class)->get(CheckKey::Lighthouse)->definition()->configSchema->validateConfig($config))->toThrow(ValidationException::class);
})->with([
    [['device_emulation' => 'tablet']], [['cpu_slowdown_modifier' => 0]], [['cpu_slowdown_modifier' => 21]],
    [['notification_settings' => ['performance' => 101]]], [['notification_settings' => ['seo' => '90']]],
    [['http_client_headers' => [['name' => 'X-Bad', 'value' => "bad\r\nheader"]]]], [['unrecognized' => true]],
]);

it('fences publication by token and rolls back reports and baselines with the recorder transaction', function (): void {
    $check = lighthouseCheck();
    $at = CarbonImmutable::parse('2026-10-02T00:00:00.123456Z');
    $runId = (int) DB::scalar("SELECT nextval('check_runs_id_seq')");
    $token = (string) Str::uuid();
    $other = (string) Str::uuid();
    $context = new CheckContext($check->site_id, $check->id, $runId, $token, $check->site->url, $at, $at->addSeconds(135), [], []);
    stageLighthouseReport($context);
    stageLighthouseReport(new CheckContext($context->siteId, $context->checkId, $runId, $other, $context->url, $at, $context->deadline, [], []));
    $store = app(CheckRegistry::class)->get(CheckKey::Lighthouse)->persistence();
    $reference = new RunReference($runId, $at);
    expect(fn () => DB::transaction(function () use ($reference, $token): void {
        app(LighthouseStaging::class)->finalize($reference, $token);
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');
    expect(DB::table('lighthouse_baselines')->count())->toBe(0)->and(DB::table('lighthouse_reports')->whereNotNull('run_ended_at')->count())->toBe(0);
    app(LighthouseStaging::class)->finalize($reference, (string) Str::uuid());
    $store->discard($runId, $token);
    $store->discard($runId, $token);
    app(LighthouseStaging::class)->finalize($reference, $other);
    app(LighthouseStaging::class)->finalize($reference, $other);
    $store->discard($runId, $other);
    $acceptedContext = new CheckContext($context->siteId, $context->checkId, $runId, $other, $context->url, $at, $context->deadline, [], []);
    expect(fn () => stageLighthouseReport($acceptedContext))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => app(LighthouseStaging::class)->finalize(new RunReference($runId, $at->addSecond()), $other))->toThrow(LogicException::class, 'different run timestamp');
    expect(DB::table('lighthouse_reports')->count())->toBe(1)
        ->and(DB::table('lighthouse_reports')->value('claim_token'))->toBe($other)
        ->and(DB::table('lighthouse_reports')->value('run_ended_at'))->toContain('.123456');
    app(AddonHistoryRetention::class)->prune($at);
    expect(DB::table('lighthouse_reports')->count())->toBe(1);
    app(AddonHistoryRetention::class)->prune($at->addMicrosecond());
    expect(DB::table('lighthouse_reports')->count())->toBe(0)->and($store->baseline($check->id)['run_id'])->toBe($runId);
    expect(fn () => app(LighthouseStaging::class)->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(LighthouseStaging::class)->stage($context, 'report', []))->toThrow(InvalidArgumentException::class);
});

it('round trips open settings and ordered headers while storing the header values encrypted', function (): void {
    $config = ['continent' => 'Europe', 'device_emulation' => 'desktop', 'cpu_slowdown_modifier' => 2.5,
        'notification_settings' => ['performance' => null, 'future' => ['enabled' => true]],
        'http_client_headers' => [['name' => 'X-Key', 'value' => 'first-secret'], ['name' => 'x-key', 'value' => 'final-secret']]];

    $check = lighthouseCheck($config);

    expect($check->fresh()->executionConfig())->toEqual($config)
        ->and($check->fresh()->executionConfig()['http_client_headers'])->toBe($config['http_client_headers'])
        ->and(DB::table('checks')->where('id', $check->id)->value('config'))->not->toContain('first-secret', 'final-secret');
});
