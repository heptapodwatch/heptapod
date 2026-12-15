<?php

declare(strict_types=1);

namespace Tests;

use Carbon\CarbonImmutable;
use Heptapod\Checks\DatabaseClock;
use Heptapod\Contracts\ControlProbe;
use Heptapod\Contracts\DiskSpaceReader;
use Heptapod\Contracts\DnsResolver;
use Heptapod\Contracts\Http\PrivateTargetGuard;
use Heptapod\Contracts\Http\TargetResolver;
use Heptapod\Contracts\LiveConnectionTerminator;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Contracts\Sleeper;
use Heptapod\Jobs\RefreshSiteIcon;
use Heptapod\Models\Incident;
use Heptapod\Testing\FakeControlProbe;
use Heptapod\Testing\FakeDiskSpaceReader;
use Heptapod\Testing\FakeLiveConnectionTerminator;
use Heptapod\Testing\FakeSleeper;
use Heptapod\Testing\FixtureOnlyDnsResolver;
use Heptapod\Testing\FixtureOnlyNetwork;
use Heptapod\Testing\FixtureOnlyTargetResolver;
use Heptapod\Testing\OffsetDatabaseClock;
use Heptapod\Testing\PhpDeliveryHandOff;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * check_runs partitions every migrated test database has besides the migration's wall-clock months. The suite
     * freezes most tests in October 2026, when the migration created exactly these months.
     */
    public const array CheckRunPartitionEpochMonths = ['2026-09', '2026-10', '2026-11'];

    /** The user actingAs() signed in on the web guard, until a real sign-in or sign-out replaces it. */
    protected ?Authenticatable $actingWebUser = null;

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        // Registered before setUpTraits migrates, so RefreshDatabase, DatabaseTruncation and explicit migrate:fresh all get it.
        $app['events']->listen(MigrationsEnded::class, static function (MigrationsEnded $event): void {
            if ($event->method !== 'up') {
                return;
            }
            foreach (self::CheckRunPartitionEpochMonths as $month) {
                $start = CarbonImmutable::parse($month.'-01T00:00:00Z');
                // Daily partitions the migration created inside an epoch month are still empty; the whole month replaces them.
                foreach (DB::select("SELECT inhrelid::regclass::text AS name FROM pg_inherits WHERE inhparent = 'check_runs'::regclass AND inhrelid::regclass::text LIKE ?", [str_replace('_', '\\_', 'check_runs_'.$start->format('Y_m').'_').'%']) as $day) {
                    DB::statement('DROP TABLE '.$day->name);
                }
                DB::statement('CREATE TABLE IF NOT EXISTS check_runs_'.$start->format('Y_m')." PARTITION OF check_runs FOR VALUES FROM ('{$start->toIso8601String()}') TO ('{$start->addMonth()->toIso8601String()}')");
            }
        });

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen([Login::class, Logout::class], function (): void {
            $this->actingWebUser = null;
        });
        // Tests that commit fixtures for independent processes leave audit, event and role rows outside the
        // RefreshDatabase transaction; the next test in this worker must start from a freshly migrated database.
        Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event): void {
            if ($event->connection->transactionLevel() === 0) {
                RefreshDatabaseState::$migrated = false;
            }
        });
        $this->app->extend(PrivateTargetGuard::class, static fn (PrivateTargetGuard $guard): FixtureOnlyNetwork => new FixtureOnlyNetwork($guard));
        $this->app->extend(TargetResolver::class, static fn (TargetResolver $resolver): FixtureOnlyTargetResolver => new FixtureOnlyTargetResolver($resolver));
        $this->app->extend(DnsResolver::class, static fn (DnsResolver $resolver): FixtureOnlyDnsResolver => new FixtureOnlyDnsResolver($resolver));
        // Every Site create/URL change dispatches the icon fetch; on the sync test queue it would reach the network.
        Bus::fake([RefreshSiteIcon::class]);
        Http::preventStrayRequests();
        Http::allowStrayRequests(FixtureOnlyNetwork::allowedHttpUrls());
        // A running dev server must not make feature tests issue SSR HTTP requests.
        Vite::useHotFile(storage_path('framework/testing.hot'));
        config(['heptapod.health.browser_urls' => []]);
        $this->app->instance(DatabaseClock::class, new OffsetDatabaseClock(0));
        // The evaluator would otherwise read the host disk: a tight CI runner or an unreadable /backups opens a
        // disk_space_low issue that exists only there. Tests about disk space bind their own samples.
        $this->app->instance(DiskSpaceReader::class, FakeDiskSpaceReader::healthy());
        $this->app->instance(ControlProbe::class, FakeControlProbe::healthy());
        $this->app->instance(LiveConnectionTerminator::class, new FakeLiveConnectionTerminator);
        $this->app->instance(Sleeper::class, new FakeSleeper);
        // The engine sends what PHP approves; tests send through the PHP parity reference of its bytes instead.
        $this->app->instance(DeliveryHandOff::class, new PhpDeliveryHandOff);
    }

    public function call(mixed $method, mixed $uri, mixed $parameters = [], mixed $cookies = [], mixed $files = [], mixed $server = [], mixed $content = null): TestResponse
    {
        if (! str_starts_with((string) parse_url($uri, PHP_URL_PATH), '/api/')) {
            // A fresh web request starts on the web guard, also after an API request in this test made Sanctum the default.
            $this->app['auth']->shouldUse('web');
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    /**
     * Every acting user brings their own signed-in session. The web group requires a session bound to its user's password
     * hash at sign-in, so acting as a user binds the in-memory test session to that user's password. Without a guard it acts on the web guard, as a fresh request does even after an API request switched the default.
     */
    public function be(Authenticatable $user, $guard = null)
    {
        $guard ??= 'web';
        $sessionGuard = $this->app['auth']->guard($guard);
        if ($sessionGuard instanceof SessionGuard) {
            $this->app['session']->put('password_hash_'.$guard, $sessionGuard->hashPasswordForCookie((string) $user->getAuthPassword()));
        }
        if ($guard === 'web') {
            $this->actingWebUser = $user;
        }

        return parent::be($user, $guard);
    }

    /**
     * Opens an incident the way its mail and webhook links do: GET /incidents/{id}, then the check page it redirects to
     * (`?incident={id}`, its block in `incident_block`), with $query added to that address.
     *
     * @param  array<string, scalar>  $query
     * @param  array<string, string>  $headers
     */
    public function getIncidentPage(Incident|int $incident, array $query = [], array $headers = []): TestResponse
    {
        $id = $incident instanceof Incident ? $incident->id : $incident;
        $target = $this->get('/incidents/'.$id)->assertFound()->headers->get('Location')
            ?? throw new \LogicException('The incident permalink must redirect.');

        return $this->get($target.($query === [] ? '' : '&'.http_build_query($query)), $headers);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
