<?php

declare(strict_types=1);

return [
    // The agent waits this long between samples (the ingest response tells it).
    'interval_seconds' => 60,
    'retention_days' => 14,
    // Instance-wide defaults; each server can change any of them (Settings…). The gauges colour by them and mark them with
    // a tick; alerting on them (a value at or above for the duration) comes with server alerts.
    'thresholds' => [
        'disk' => ['percent' => 90, 'minutes' => 15],
        'memory' => ['percent' => 90, 'minutes' => 10],
        // The 5-minute load at or above this many times the vCPU count.
        'load' => ['per_core' => 2.0, 'minutes' => 15],
        // "No report" once the newest report is this old: two missed intervals.
        'no_report_minutes' => 2,
        // A Warning (no alert, not in the mark) once the agent has reported a required reboot for this many days; 0 never.
        'reboot_pending_days' => 14,
    ],
    // The Waiting line and the cut-offs of the verdicts over the rolled-up days (ServerMetrics::verdicts).
    'verdicts' => [
        // Waiting (PSI): a sample is over the line once processes waited this share of its interval.
        'waiting_percent' => 10.0,
        // Short: over the line in at least this share of the samples.
        'short_share_percent' => 5.0,
        // Tight at peaks: an hourly RAM or disk space peak within this many points of its alert threshold; waiting (PSI)
        // and load per vCPU count at their line, so a nightly backup's few percent of disk I/O waiting stays quiet.
        'tight_within_points' => 5.0,
        // ...and only on at least this many days: a one-off (an install, an upgrade) is no pattern.
        'tight_min_days' => 2,
        // Mostly unused: the 95th percentile of the hourly peaks stays under these (percent; io is the disk I/O waiting
        // share). Disk space is off (0): small fixed partitions such as /boot/efi would read as unused on every server.
        'unused_below' => ['cpu' => 20.0, 'memory' => 40.0, 'disk' => 0.0, 'io' => 1.0],
        // A day counts as "over the threshold all day" only when the mount's samples cover this share of the day.
        'day_coverage_percent' => 90.0,
        // The disk forecast needs this many daily low points and says nothing beyond max_days.
        'forecast_min_days' => 7,
        'forecast_max_days' => 365,
    ],
    'agent_release_url' => 'https://github.com/heptapodwatch/heptapod/releases/download',
    // Heptapod's own host (System → Server), reported by the agent bundled with the install (the host-agent service).
    'host_agent' => [
        // The host_agent volume: the provisioning run writes the agent's token here (ProvisionHostAgent), the agent reads it.
        'directory' => '/etc/heptapod-agent',
        // The token file's group: the agent's (user 65534:65534 in the compose files), so the file is 0640.
        'group' => 65534,
        // "No report" for an own host that never reported counts from its row's creation plus this start-up grace.
        'start_grace_minutes' => 5,
    ],
];
