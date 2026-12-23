<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerIssueKind;
use Illuminate\Support\Facades\DB;

final readonly class UpdateServerSettings
{
    public function __construct(private EvaluateServerIssues $issues) {}

    /** @return array<string, list<string>> the Settings… form (ServersController::update, HostServerController::update) */
    public static function rules(): array
    {
        $minutes = ['required', 'integer', 'between:1,1440'];
        $percent = ['required', 'integer', 'between:1,100'];
        $mount = ['string', 'starts_with:/', 'max:256', 'distinct'];

        return [
            'name' => ['required', 'string', 'max:120'],
            'mounts' => ['present', 'array', 'list', 'max:32'], 'mounts.*' => ['array:mount,percent,minutes'], 'mounts.*.mount' => ['required', ...$mount],
            'mounts.*.percent' => $percent, 'mounts.*.minutes' => $minutes,
            'ignored_mounts' => ['present', 'array', 'list', 'max:32'], 'ignored_mounts.*' => $mount,
            'ignored_services' => ['present', 'array', 'list', 'max:32'], 'ignored_services.*' => ['string', 'max:255', EvaluateServerIssues::ServiceUnit, 'distinct'],
            'memory_percent' => $percent, 'memory_minutes' => $minutes,
            'load_per_core' => ['required', 'numeric', 'between:0.1,100', 'decimal:0,1'], 'load_minutes' => $minutes,
            'no_report_minutes' => ['required', 'integer', 'between:2,60'],
            'reboot_pending_days' => ['required', 'integer', 'between:0,365'],
        ];
    }

    /**
     * Saves the name and keeps only the thresholds that differ from the instance defaults, so a server on the defaults
     * follows a later change of them; a mount's percent and duration are kept each on its own. An ignored mount keeps no
     * threshold, and its open disk issue ends without a recovery alert, as an ignored service's issue does. Changed thresholds apply from the next sample.
     *
     * @param  array{name: string, mounts: list<array{mount: string, percent: int|numeric-string, minutes: int|numeric-string}>, ignored_mounts: list<string>, ignored_services: list<string>, memory_percent: int|numeric-string, memory_minutes: int|numeric-string, load_per_core: int|float|numeric-string, load_minutes: int|numeric-string, no_report_minutes: int|numeric-string, reboot_pending_days: int|numeric-string}  $values  validated (ServersController::update), numbers possibly as text
     */
    public function __invoke(Server $server, array $values): void
    {
        $defaults = ServerThresholdsData::defaults();
        $ignored = array_values(array_unique($values['ignored_mounts']));
        sort($ignored);
        $ignoredServices = $values['ignored_services'];
        sort($ignoredServices);
        $mounts = [];
        foreach ($values['mounts'] as $mount) {
            $custom = array_filter(['percent' => (int) $mount['percent'], 'minutes' => (int) $mount['minutes']],
                static fn (int $value, string $key): bool => $value !== $defaults->{'disk_'.$key}, ARRAY_FILTER_USE_BOTH);
            if ($custom !== [] && ! in_array($mount['mount'], $ignored, true)) {
                $mounts[] = ['mount' => $mount['mount'], ...$custom];
            }
        }
        usort($mounts, static fn (array $a, array $b): int => strcmp($a['mount'], $b['mount']));
        $settings = array_filter([
            'memory_percent' => (int) $values['memory_percent'], 'memory_minutes' => (int) $values['memory_minutes'],
            'load_per_core' => (float) $values['load_per_core'], 'load_minutes' => (int) $values['load_minutes'],
            'no_report_minutes' => (int) $values['no_report_minutes'], 'reboot_pending_days' => (int) $values['reboot_pending_days'],
        ], static fn (int|float $value, string $key): bool => $value !== $defaults->{$key}, ARRAY_FILTER_USE_BOTH);
        if ($mounts !== []) {
            $settings['mounts'] = $mounts;
        }
        if ($ignored !== []) {
            $settings['ignored_mounts'] = $ignored;
        }
        if ($ignoredServices !== []) {
            $settings['ignored_services'] = $ignoredServices;
        }
        DB::transaction(function () use ($server, $values, $settings, $ignored, $ignoredServices): void {
            $locked = $this->issues->lock($server->id) ?? abort(404);
            $locked->forceFill(['name' => $values['name'], 'settings' => $settings])->save();
            $this->issues->end($locked, 'mount_ignored', CarbonImmutable::now('UTC'), ServerIssueKind::DiskFull, $ignored);
            $this->issues->end($locked, 'service_ignored', CarbonImmutable::now('UTC'), ServerIssueKind::ServiceFailing, $ignoredServices);
        });
    }
}
