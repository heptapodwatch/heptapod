<?php

declare(strict_types=1);

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * SYNTHETIC dev-only servers for the Servers list and server page: six servers with 14 days of one-minute samples written
 * straight into server_samples (the ingest path takes only the last minutes), deterministic. A nightly backup at 02:00
 * (RAM, disk and I/O spikes), a busy 2-vCPU web host, an idle staging host, a growing file share, a host whose load is
 * high from I/O wait, one without PSI, over its disk threshold and with a reboot pending for 16 days (the Warning), a
 * small mail relay near its RAM line. Re-running
 * replaces these six. Run after scripts/dev-up.sh with servers switched on:
 *   php artisan db:seed --class=ServersDemoSeeder && php artisan schedule:test --name=servers:roll-up-days
 * They stay "Reporting" without an agent: last_report_at is now and their "No report after" is 7 days.
 */
final class ServersDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \LogicException('Demo fixtures are restricted to local and testing environments.');
        }
        $random = new Randomizer(new Mt19937(20261128));
        $gib = 1024 ** 3;
        $gb = 1000 ** 3;
        $now = CarbonImmutable::now('UTC')->startOfMinute();
        $minutes = 14 * 1440;
        $start = $now->subMinutes($minutes - 1);
        $noise = static fn (float $spread): float => $random->getFloat(-1, 1) * $spread;
        $clamp = static fn (float $value, float $low = 0, float $high = 100): float => max($low, min($high, $value));
        // Daytime traffic 0..1, peaking at 14:00 UTC.
        $traffic = static fn (float $hour): float => max(0, sin(M_PI * ($hour - 6) / 16)) ** 1.5;
        // The nightly backup 02:00–02:45: 0..1 while it writes; the dump file stays until 05:00.
        $backup = static fn (float $hour): float => $hour >= 2 && $hour < 2.75 ? ($hour - 2) / 0.75 : 0.0;
        $dumpKept = static fn (float $hour): float => $hour >= 2 && $hour < 5 ? min(1, ($hour - 2) / 0.75) : 0.0;

        /** @var array<string, array{host: string, ips: list<string>, cores: int, memory: int, distro: string, mounts: array<string, int>, rebootDaysAgo?: int, settings?: array<string, mixed>, sample: \Closure(float, int): array{cpu: float, load: float, psi: array<string, array{float, float}>, memory: float, disks: array<string, float>}}> $servers */
        $servers = [
            'web-busy' => ['host' => 'web-busy.fsn1.example.net', 'ips' => ['49.12.88.204', '10.0.0.2'], 'cores' => 2, 'memory' => 4 * $gib, 'distro' => 'Debian 13',
                'mounts' => ['/' => 80 * $gb], 'sample' => static function (float $h) use ($traffic, $backup, $dumpKept, $noise, $clamp, $random): array {
                    $a = $clamp($traffic($h) + $noise(0.15) + ($random->getInt(0, 40) === 0 ? 0.5 : 0), 0, 1.2);
                    $perCore = $clamp(0.5 + 3.5 * $a ** 2 + $noise(0.2), 0.3, 5);

                    return ['cpu' => $clamp(22 + 55 * $a + $noise(8), 2), 'load' => $perCore * 2,
                        'psi' => ['cpu' => [$clamp(4 + 38 * $a ** 2 + $noise(3)), 0], 'memory' => [$clamp(0.2 + $noise(0.2)), 0.05], 'io' => [$clamp(0.8 + 7 * $backup($h) + $noise(0.5)), $clamp(0.2 + 3 * $backup($h))]],
                        'memory' => $clamp(55 + 6 * $a + 18 * $backup($h) + $noise(2)), 'disks' => ['/' => 62 + 8 * $dumpKept($h)]];
                }],
            'db-iowait' => ['host' => 'db-1', 'ips' => ['78.47.11.23'], 'cores' => 4, 'memory' => 16 * $gib, 'distro' => 'Ubuntu 24.04', 'rebootDaysAgo' => 5,
                'mounts' => ['/' => 40 * $gb, '/var/lib/postgresql' => 200 * $gb], 'sample' => static function (float $h, int $i) use ($traffic, $backup, $dumpKept, $noise, $clamp): array {
                    $a = $clamp($traffic($h) + $noise(0.2), 0, 1.2);
                    $io = $clamp(3 + 16 * $a + 12 * $backup($h) + $noise(3));

                    return ['cpu' => $clamp(8 + 7 * $a + $noise(2), 1), 'load' => $clamp(4 + 5 * $a + 3 * $backup($h) + $noise(0.8), 0.5, 20),
                        'psi' => ['cpu' => [$clamp(1.5 + $noise(1)), 0], 'memory' => [$clamp(0.8 + 2 * $backup($h) + $noise(0.4)), $clamp(0.2 + $backup($h))], 'io' => [$io, $clamp($io * 0.55)]],
                        'memory' => $clamp(73 + 3 * $a + 17 * $backup($h) + $noise(1.5)), 'disks' => ['/' => 45 + 8 * $dumpKept($h), '/var/lib/postgresql' => 71 + 0.05 * $i / 1440]];
                }],
            'staging' => ['host' => 'staging', 'ips' => ['95.217.40.12', '2a01:4f9:3a:1f::2'], 'cores' => 2, 'memory' => 2 * $gib, 'distro' => 'Debian 12',
                'mounts' => ['/' => 40 * $gb], 'sample' => static fn (float $h): array => ['cpu' => $clamp(1.5 + $noise(1) + 20 * $backup($h), 0.2),
                    'load' => $clamp(0.05 + $noise(0.04) + 0.6 * $backup($h), 0, 4),
                    'psi' => ['cpu' => [$clamp(0.05 + $noise(0.05)), 0], 'memory' => [0.0, 0.0], 'io' => [$clamp(0.1 + 2 * $backup($h) + $noise(0.1)), $clamp($backup($h))]],
                    'memory' => $clamp(37 + 15 * $backup($h) + $noise(1)), 'disks' => ['/' => 22 + 8 * $dumpKept($h)]]],
            'files' => ['host' => 'files.hel1.example.net', 'ips' => ['65.108.4.71'], 'cores' => 4, 'memory' => 8 * $gib, 'distro' => 'Debian 13',
                'mounts' => ['/' => 60 * $gb, '/srv/files' => 100 * $gb], 'sample' => static function (float $h, int $i) use ($traffic, $backup, $dumpKept, $noise, $clamp): array {
                    $a = $clamp($traffic($h) + $noise(0.15), 0, 1);

                    return ['cpu' => $clamp(10 + 15 * $a + 25 * $backup($h) + $noise(3), 1), 'load' => $clamp(4 * (0.3 + 0.6 * $a + 0.8 * $backup($h)) + $noise(0.3), 0.1, 12),
                        'psi' => ['cpu' => [$clamp(1 + 3 * $a + $noise(0.6)), 0], 'memory' => [$clamp(0.3 + $noise(0.2)), 0.0], 'io' => [$clamp(1 + 5 * $backup($h) + $noise(0.5)), $clamp(0.3 + 2 * $backup($h))]],
                        // 0.4 GB a day on /srv/files (100 GB): +0.4 points a day.
                        'memory' => $clamp(48 + 5 * $a + 16 * $backup($h) + $noise(1.5)), 'disks' => ['/' => 41 + 8 * $dumpKept($h), '/srv/files' => 74 + 0.4 * $i / 1440 + 2 * $dumpKept($h)]];
                }],
            'legacy-centos' => ['host' => 'legacy-centos', 'ips' => ['88.198.23.9'], 'cores' => 4, 'memory' => 8 * $gib, 'distro' => 'CentOS 7',
                'settings' => ['mounts' => [['mount' => '/', 'percent' => 80]]],
                'mounts' => ['/' => 100 * $gb], 'sample' => static function (float $h) use ($traffic, $backup, $dumpKept, $noise, $clamp): array {
                    $a = $clamp($traffic($h) + $noise(0.2), 0, 1.2);
                    // A nightly import 01:00–01:50 pushes the 5-minute load past 2 × 4 vCPU.
                    $import = $h >= 1 && $h < 1.83 ? 1 : 0;

                    return ['cpu' => $clamp(15 + 35 * $a + 40 * $import + $noise(5), 1), 'load' => $clamp(1 + 2 * $a + 8 * $import + $noise(0.5), 0.1, 16), 'psi' => [],
                        'memory' => $clamp(61 + 4 * $a + 18 * $backup($h) + $noise(1.5)), 'disks' => ['/' => 84 + 6 * $dumpKept($h)]];
                }],
            'mail-relay' => ['host' => 'mx1.example.net', 'ips' => ['116.203.9.14'], 'cores' => 1, 'memory' => $gib, 'distro' => 'Debian 12',
                'mounts' => ['/' => 25 * $gb], 'sample' => static function (float $h, int $i) use ($traffic, $noise, $clamp): array {
                    $a = $clamp($traffic($h) + $noise(0.2), 0, 1);

                    return ['cpu' => $clamp(6 + 8 * $a + $noise(2), 1), 'load' => $clamp(0.2 + 0.4 * $a + $noise(0.1), 0.02, 3),
                        'psi' => ['cpu' => [$clamp(0.6 + $noise(0.3)), 0], 'memory' => [$clamp(4 + 5 * $a + $noise(1.5)), $clamp(1 + 2 * $a)], 'io' => [$clamp(1 + 2 * $a + $noise(0.5)), $clamp(0.5 + $a)]],
                        'memory' => $clamp(80 + 6 * $a + $noise(1.5)), 'disks' => ['/' => 52 + 0.02 * $i / 1440]];
                }],
        ];

        DB::table('servers')->whereIn('name', array_keys($servers))->delete();
        foreach ($servers as $name => $spec) {
            $serverId = DB::table('servers')->insertGetId(['public_id' => strtolower((string) Str::ulid()), 'name' => $name, 'token_hash' => hash('sha256', Str::random(40)),
                'last_report_at' => $now, 'agent_version' => '0.1.0', 'agent_os' => 'linux', 'agent_arch' => 'amd64', 'agent_distro' => $spec['distro'],
                'agent_kernel' => '6.12.48', 'hostname' => $spec['host'], 'ips' => json_encode($spec['ips'], JSON_THROW_ON_ERROR),
                'settings' => json_encode(['no_report_minutes' => 10080, ...($spec['settings'] ?? [])], JSON_THROW_ON_ERROR),
                'reboot_required_since' => $name === 'legacy-centos' ? $now->subDays(16) : null, 'created_at' => $start, 'updated_at' => $now]);
            // The agent's first read after a restart has no pressure share yet.
            $restartAt = isset($spec['rebootDaysAgo']) ? $minutes - $spec['rebootDaysAgo'] * 1440 : 0;
            $rows = [];
            for ($i = 0; $i < $minutes; $i++) {
                $at = $start->addMinutes($i);
                $v = $spec['sample']($at->hour + $at->minute / 60, $i);
                $metrics = [
                    'cpu' => ['cores' => $spec['cores'], 'used_percent' => round($v['cpu'], 1)],
                    'load' => ['1' => round($v['load'] * (1 + $noise(0.1)), 2), '5' => round($v['load'], 2), '15' => round($v['load'] * 0.9, 2)],
                    'memory' => ['total_bytes' => $spec['memory'], 'available_bytes' => (int) round($spec['memory'] * (1 - $v['memory'] / 100))],
                    'filesystems' => array_map(static fn (string $mount, int $total): array => ['mount' => $mount, 'total_bytes' => $total,
                        'free_bytes' => (int) round($total * (1 - min(99.5, $v['disks'][$mount]) / 100))], array_keys($spec['mounts']), $spec['mounts']),
                    'host' => ['uptime_seconds' => $restartAt > 0 ? max(60, ($i - $restartAt) * 60) : 86400 * 40 + $i * 60, 'reboot_required' => $name === 'legacy-centos'],
                    'updates' => ['pending' => $name === 'legacy-centos' ? 14 : 0, 'security' => $name === 'legacy-centos' ? 3 : 0],
                ];
                if ($v['psi'] !== [] && $i !== $restartAt) {
                    $metrics['pressure'] = array_map(static fn (array $share): array => ['some' => round($share[0], 2), 'full' => round($share[1], 2)], $v['psi']);
                }
                $rows[] = ['server_id' => $serverId, 'sample_id' => (string) Str::uuid(), 'observed_at' => $at->format('Y-m-d H:i:s.uP'), 'received_at' => $at->addSecond()->format('Y-m-d H:i:s.uP'),
                    'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR)];
                if (count($rows) === 1000) {
                    DB::table('server_samples')->insert($rows);
                    $rows = [];
                }
            }
            DB::table('server_samples')->insert($rows);
        }
    }
}
