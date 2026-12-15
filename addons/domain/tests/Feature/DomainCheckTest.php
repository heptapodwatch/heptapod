<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\CreateSite;
use Heptapod\Addons\Domain\DomainSnapshot;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunReference;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

function domainCheckFor(string $url = 'https://www.example.com', array $config = []): Check
{
    $site = Site::factory()->create(['url' => $url]);

    return Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::Domain,
        'config' => app(CheckRegistry::class)->get(CheckKey::Domain)->definition()->configSchema->validateConfig($config)]);
}

/** An attempt of $check with its own run identity, as a claimed run stages its addon datasets. */
function domainAttempt(Check $check, ?int $runId = null): CheckContext
{
    $at = CarbonImmutable::now();

    return new CheckContext($check->site_id, $check->id, $runId ?? (int) DB::scalar("SELECT nextval('check_runs_id_seq')"), (string) Str::uuid(), $check->site->url, $at, $at->addSeconds(120), [], []);
}

/** The registration snapshot the engine stages for an RDAP answer about example.com. */
function domainSnapshotRow(): array
{
    return new DomainSnapshot('example.com', 'Example registrar', '2028-08-13T04:00:00+00:00', null, null, null, CarbonImmutable::now()->toIso8601String(),
        ['ns1.example.com'], ['active' => true], ['objectClassName' => 'domain', 'ldhName' => 'example.com'], 'exact', 'rdap', 'https://rdap.example.com/', null)->toArray();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

it('enables domain by default while preserving compatible monitor settings', function (string $scheme): void {
    $site = app(CreateSite::class)(Client::factory()->create()->id, [
        'url' => $scheme.'://www.example.com',
        'domain_check_settings' => ['expires_soon_threshold_in_days' => 30],
    ]);
    $check = $site->checks()->where('type', CheckKey::Domain)->firstOrFail();
    expect($check->enabled)->toBeTrue()->and($check->config)->toBe(['expires_soon_threshold_in_days' => 30]);
})->with(['http', 'https']);

it('rejects invalid thresholds and editable detection reasons at the config boundary', function (): void {
    $schema = app(CheckRegistry::class)->get(CheckKey::Domain)->definition()->configSchema;
    foreach ([-1, '30', 1.5] as $invalid) {
        expect(fn () => $schema->validateConfig(['expires_soon_threshold_in_days' => $invalid]))->toThrow(ValidationException::class);
    }
    expect(fn () => $schema->validateConfig(['not_supported_reason' => 'registry_does_not_publish']))->toThrow(ValidationException::class);
});

it('keeps the accepted registration baseline across raw retention', function (): void {
    $check = domainCheckFor();
    $store = app(CheckRegistry::class)->get(CheckKey::Domain)->persistence();
    foreach ([1, 2] as $second) {
        $this->travel($second)->seconds();
        $attempt = domainAttempt($check);
        $store->stage($attempt, 'snapshot', [domainSnapshotRow()]);
        $store->finalize(new RunReference($attempt->runId, $attempt->startedAt), $attempt->claimToken);
    }
    $baseline = DB::table('domain_snapshots')->orderByDesc('run_id')->value('run_id');

    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addDays(61));

    expect(DB::table('domain_snapshots')->pluck('run_id')->all())->toBe([$baseline]);
});

it('fences staging, finalization, rollback and repeated discard by attempt token', function (): void {
    $check = domainCheckFor();
    $context = domainAttempt($check, 123);
    $other = domainAttempt($check, 123);
    $store = app(CheckRegistry::class)->get(CheckKey::Domain)->persistence();
    $run = new RunReference(123, $context->startedAt->addSecond()->setMicrosecond(123456));
    $store->finalize($run, $context->claimToken);
    $store->discard(123, $context->claimToken);
    expect(DB::table('domain_snapshots')->count())->toBe(0);
    $store->stage($context, 'snapshot', [domainSnapshotRow()]);
    $store->stage($other, 'snapshot', [domainSnapshotRow()]);
    expect(fn () => DB::transaction(function () use ($store, $run, $context): void {
        $store->finalize($run, $context->claimToken);
        throw new RuntimeException('recorder rollback');
    }))->toThrow(RuntimeException::class, 'recorder rollback');
    expect(DB::table('domain_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);
    $store->finalize($run, (string) Str::uuid());
    expect(DB::table('domain_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);
    $store->finalize($run, $other->claimToken);
    $store->finalize($run, $other->claimToken);
    $store->discard(123, $context->claimToken);
    $store->discard(123, $context->claimToken);
    $store->discard(123, $other->claimToken);
    expect(DB::table('domain_snapshots')->count())->toBe(1)->and(DB::table('domain_snapshots')->value('run_ended_at'))->toContain('.123456');
    expect(fn () => $store->stage($other, 'snapshot', [domainSnapshotRow()]))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => $store->finalize(new RunReference(123, $context->startedAt), $other->claimToken))->toThrow(LogicException::class);
    expect(fn () => $store->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
    expect(fn () => $store->stage($context, 'snapshot', []))->toThrow(InvalidArgumentException::class);
});
