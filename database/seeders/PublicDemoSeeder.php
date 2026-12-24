<?php

declare(strict_types=1);

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Heptapod\Actions\Notifications\SaveNotificationChannel;
use Heptapod\Contracts\CheckKey;
use Heptapod\Enums\RecipientKind;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunRollupDaily;
use Heptapod\Models\NotificationPreference;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * SYNTHETIC additions to the agency scenario for the recorded public demo (demo/build.sh): the six demo servers, one with a failed service, and 90
 * days of Lighthouse averages and three days of regular uptime runs, which the raw runs of a fresh seed cannot fill, and two team channels nothing is sent to.
 * Deterministic; run it once per seed.
 */
final class PublicDemoSeeder extends Seeder
{
    private const int LighthouseDays = 90;

    public function run(): void
    {
        $this->call(ServersDemoSeeder::class);

        foreach ([['mail', 'Operations', ['email' => 'operations@hollisandpike.example']], ['slackWebhook', '#client-sites', ['url' => 'https://hooks.hollisandpike.example/client-sites']]] as [$kind, $label, $config]) {
            $channel = app(SaveNotificationChannel::class)->add(RecipientKind::Team, null, null, ['channel' => $kind, 'label' => $label, 'locale' => 'en', 'config' => $config]);
            NotificationPreference::writeGrid($channel->id, NotificationPreference::defaults(RecipientKind::Team));
        }

        $this->ownHost('staging');
        $this->failedService('mail-relay', 'opendkim.service');
        $this->uptimeRuns();

        $random = new Randomizer(new Mt19937(20261223));
        $today = CarbonImmutable::now('UTC')->startOfDay();
        foreach (Check::query()->where('type', CheckKey::Lighthouse)->get() as $check) {
            $latest = CheckRun::query()->where('check_id', $check->id)->latest('ended_at')->firstOrFail();
            $metrics = array_filter($latest->metrics ?? [], is_numeric(...));
            for ($daysAgo = self::LighthouseDays; $daysAgo >= 1; $daysAgo--) {
                $averages = [];
                foreach ($metrics as $name => $value) {
                    // Scores move by a point or two, timings by up to 12 %, and both were a little worse three months ago.
                    $age = $daysAgo / self::LighthouseDays;
                    $averages[$name] = str_ends_with($name, '_score')
                        ? max(0, min(100, (int) round($value - 4 * $age + $random->getFloat(-1.5, 1.5))))
                        : round($value * (1 + 0.18 * $age + $random->getFloat(-0.12, 0.12)), 4);
                }
                CheckRunRollupDaily::query()->updateOrCreate(
                    ['check_id' => $check->id, 'bucket_start' => $today->subDays($daysAgo)],
                    ['computed_at' => $today, 'succeeded_count' => 1, 'warning_count' => 0, 'failed_count' => 0, 'errored_count' => 0,
                        'metric_sums' => $averages, 'metric_counts' => array_map(static fn (): int => 1, $averages), 'metric_p95' => $averages],
                );
            }
        }
    }

    /**
     * System shows the host this instance runs on, and the agent of a development stack reports the real machine. A recording is
     * public, so every trace of that machine is replaced with the samples of the demo server $source.
     */
    private function ownHost(string $source): void
    {
        $host = DB::table('servers')->where('own_host', true)->value('id') ?? throw new \LogicException('scripts/dev-up.sh registers the own host.');
        $from = DB::table('servers')->where('name', $source)->value('id') ?? throw new \LogicException("ServersDemoSeeder seeds no server {$source}.");
        DB::table('server_samples')->where('server_id', $host)->delete();
        DB::insert('INSERT INTO server_samples (server_id, sample_id, observed_at, received_at, metrics) SELECT ?, gen_random_uuid(), observed_at, received_at, metrics FROM server_samples WHERE server_id = ?', [$host, $from]);
        DB::statement('UPDATE servers host SET hostname = ?, ips = ?, agent_version = source.agent_version, agent_os = source.agent_os, agent_arch = source.agent_arch,
            agent_distro = source.agent_distro, agent_kernel = source.agent_kernel, settings = source.settings, last_report_at = source.last_report_at, reboot_required_since = NULL
            FROM servers source WHERE host.id = ? AND source.id = ?', ['monitor.hollisandpike.example', json_encode(['203.0.113.20'], JSON_THROW_ON_ERROR), $host, $from]);
    }

    /** Every demo server reports its services; $unit on $server has been failing for 40 minutes, with the issue that follows. */
    private function failedService(string $server, string $unit): void
    {
        $now = CarbonImmutable::now('UTC');
        $failedAt = $now->subMinutes(40);
        $failure = ['failed_at' => $failedAt->format('Y-m-d\TH:i:s\Z'), 'result' => 'exit-code'];
        $serverId = DB::table('servers')->where('name', $server)->value('id') ?? throw new \LogicException("ServersDemoSeeder seeds no server {$server}.");
        DB::update("UPDATE server_samples SET metrics = jsonb_set(metrics, '{services}', '[]') WHERE observed_at > ?", [$now->subDay()->toIso8601String()]);
        DB::update("UPDATE server_samples SET metrics = jsonb_set(metrics, '{services}', ?::jsonb) WHERE server_id = ? AND observed_at > ?",
            [json_encode([['unit' => $unit, 'state' => 'failed', 'restarts' => 0, 'timer' => false, ...$failure]], JSON_THROW_ON_ERROR), $serverId, $failedAt->toIso8601String()]);
        // What EvaluateServerIssues opens after five failed minutes; no event, so nothing is routed to a channel.
        DB::table('server_issues')->insert(['server_id' => $serverId, 'kind' => 'service_failing', 'scope' => $unit,
            'opened_at' => $failedAt->addMinutes(5), 'opened_values' => json_encode(['cause' => 'failed', ...$failure], JSON_THROW_ON_ERROR)]);
    }

    /**
     * One successful uptime run every ten minutes for three days, outside the check's outages: the agency scenario seeds a
     * few a day, which leaves the 24-hour bar and the response times mostly without data. Response times follow the day.
     */
    private function uptimeRuns(): void
    {
        $now = CarbonImmutable::now('UTC');
        DB::statement('SELECT setseed(0.42)');
        DB::statement(<<<'SQL'
            INSERT INTO check_runs (check_id, check_type, result, started_at, ended_at, summary, metrics, evidence)
            SELECT c.id, 'uptime', 'succeeded', run.at, run.at + make_interval(secs => run.total), 'uptime.succeeded',
                jsonb_build_object('date', to_char(run.at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"+00:00"'),
                    'total_time_in_seconds', run.total, 'dns_time_in_seconds', 0.012, 'tcp_time_in_seconds', 0.019,
                    'ssl_handshake_time_in_seconds', 0.034, 'download_time_in_seconds', 0.021,
                    'remote_server_processing_time_in_seconds', round(run.total - 0.086, 3)),
                (SELECT evidence FROM check_runs WHERE check_id = c.id AND result = 'succeeded' ORDER BY ended_at DESC LIMIT 1)
            FROM checks c
            CROSS JOIN LATERAL (
                SELECT at, round((0.21 + c.id % 7 * 0.035 + 0.09 * sin(extract(hour FROM at) / 24 * pi()) + random() * 0.07)::numeric, 3) AS total
                FROM generate_series(CAST(? AS timestamptz), CAST(? AS timestamptz), interval '10 minutes') AS at
            ) run
            WHERE c.type = 'uptime' AND NOT EXISTS (
                SELECT 1 FROM incidents i WHERE i.check_id = c.id
                    AND run.at BETWEEN i.first_failure_at - interval '1 minute' AND coalesce(i.resolved_at, CAST(? AS timestamptz)) + interval '1 minute'
            )
            SQL, [$now->subDays(3)->toIso8601String(), $now->subMinutes(35)->toIso8601String(), $now->toIso8601String()]);
    }
}
