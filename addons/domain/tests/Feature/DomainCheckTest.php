<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Support\ReviewOutcomes;
use Heptapod\Actions\CreateSite;
use Heptapod\Addons\Domain\DomainMetrics;
use Heptapod\Addons\Domain\DomainPersistence;
use Heptapod\Addons\Domain\DomainSnapshot;
use Heptapod\Addons\Domain\DomainUpcomingSource;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Site;
use Heptapod\Queries\SiteDetailReader;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\ResultRecorder;
use Tests\Support\Recording\Staging\DomainStaging;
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
        app(DomainStaging::class)->stage($attempt, 'snapshot', [domainSnapshotRow()]);
        app(DomainStaging::class)->finalize(new RunReference($attempt->runId, $attempt->startedAt), $attempt->claimToken);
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
    app(DomainStaging::class)->finalize($run, $context->claimToken);
    $store->discard(123, $context->claimToken);
    expect(DB::table('domain_snapshots')->count())->toBe(0);
    app(DomainStaging::class)->stage($context, 'snapshot', [domainSnapshotRow()]);
    app(DomainStaging::class)->stage($other, 'snapshot', [domainSnapshotRow()]);
    expect(fn () => DB::transaction(function () use ($run, $context): void {
        app(DomainStaging::class)->finalize($run, $context->claimToken);
        throw new RuntimeException('recorder rollback');
    }))->toThrow(RuntimeException::class, 'recorder rollback');
    expect(DB::table('domain_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);
    app(DomainStaging::class)->finalize($run, (string) Str::uuid());
    expect(DB::table('domain_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);
    app(DomainStaging::class)->finalize($run, $other->claimToken);
    app(DomainStaging::class)->finalize($run, $other->claimToken);
    $store->discard(123, $context->claimToken);
    $store->discard(123, $context->claimToken);
    $store->discard(123, $other->claimToken);
    expect(DB::table('domain_snapshots')->count())->toBe(1)->and(DB::table('domain_snapshots')->value('run_ended_at'))->toContain('.123456');
    expect(fn () => app(DomainStaging::class)->stage($other, 'snapshot', [domainSnapshotRow()]))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => app(DomainStaging::class)->finalize(new RunReference(123, $context->startedAt), $other->claimToken))->toThrow(LogicException::class);
    expect(fn () => app(DomainStaging::class)->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(DomainStaging::class)->stage($context, 'snapshot', []))->toThrow(InvalidArgumentException::class);
});

it('stores an empty registry status map as a JSON object, not a list', function (): void {
    $attempt = domainAttempt(domainCheckFor());

    app(DomainStaging::class)->stage($attempt, 'snapshot', [[...domainSnapshotRow(), 'domain_statuses' => []]]);

    expect(DB::scalar("SELECT jsonb_typeof(snapshot->'domain_statuses') FROM domain_snapshots"))->toBe('object')
        ->and(DB::scalar("SELECT (snapshot->'domain_statuses')::text FROM domain_snapshots"))->toBe('{}');
});

it('replaces the operator registration baseline with a private-suffix snapshot that neither the detail nor upcoming expiries show', function (): void {
    // co.com is a domain at Verisign and, in the PSL private section, the suffix of re.co.com.
    $check = domainCheckFor('https://co.com');
    $record = function (Closure $outcome) use ($check): void {
        $this->travel(1)->seconds();
        $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
        expect(app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(), $outcome($context)))->accepted)->toBeTrue();
    };
    $record(static fn (CheckContext $context): CheckOutcome => ReviewOutcomes::domain($context, 'co.com', CarbonImmutable::now()->addDays(60)));
    $upcoming = fn (): array => app(DomainUpcomingSource::class)->read([$check->id], CarbonImmutable::now(), CarbonImmutable::now()->addDays(90));
    expect($upcoming())->toHaveCount(1);

    $check->site->update(['url' => 'https://www.re.co.com']);
    $record(static function (CheckContext $context): CheckOutcome {
        app(DomainStaging::class)->stage($context, 'snapshot', [[...domainSnapshotRow(), 'domain' => 're.co.com', 'registrar' => null, 'expires_at' => null,
            'nameservers' => [], 'domain_statuses' => [], 'rdap_domain_response' => null, 'source' => null, 'server' => '', 'not_supported_reason' => 'private_suffix']]);

        return new CheckOutcome(RunResult::Succeeded, 'domain.private_suffix', ['domain' => 're.co.com', 'suffix' => 'co.com'], new DomainMetrics(null, null));
    });

    expect(app(SiteDetailReader::class)->detail($check->refresh()))->toBeNull()
        ->and($upcoming())->toBe([])
        ->and(app(DomainPersistence::class)->latest($check->id)['snapshot'])->toMatchArray(['domain' => 're.co.com', 'expires_at' => null, 'source' => null, 'not_supported_reason' => 'private_suffix']);
});
