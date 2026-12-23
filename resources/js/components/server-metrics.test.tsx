import { cleanup, render } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { ServerSummaryStrip } from '@/components/server-metrics';
import i18n from '@/lib/i18n';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));

afterEach(async () => {
    cleanup();
    await i18n.changeLanguage('en');
});

type Verdict = Heptapod.Addons.Servers.Data.ServerVerdictData;

const thresholds = {
    disk_percent: 90,
    disk_minutes: 15,
    mounts: [],
    memory_percent: 90,
    memory_minutes: 10,
    load_per_core: 2,
    load_minutes: 15,
    no_report_minutes: 2,
    reboot_pending_days: 14,
};

const values: Heptapod.Addons.Servers.Data.ServerValuesData = {
    observed_at: '2026-11-27T07:00:00Z',
    cores: 2,
    cpu_used_percent: 20,
    load_5: 1,
    memory_total_bytes: 1000,
    memory_available_bytes: 500,
    filesystems: [
        { mount: '/', total_bytes: 1000, free_bytes: 500 },
        { mount: '/srv', total_bytes: 1000, free_bytes: 300 },
    ],
    uptime_seconds: 3600,
    reboot_required: null,
    updates_pending: null,
    updates_security: null,
    services: null,
};

const server: Heptapod.Addons.Servers.Data.ServerRowData & {
    values: Heptapod.Addons.Servers.Data.ServerValuesData;
} = {
    id: 1,
    name: 'web-1',
    state: 'reporting',
    last_report_at: '2026-11-27T07:00:00Z',
    agent_version: '0.1.0',
    values,
    thresholds,
    ignored_mounts: [],
    ignored_services: [],
    site_count: 0,
    hostname: null,
    agent_os: null,
    agent_arch: null,
    agent_distro: null,
    agent_kernel: null,
    ips: [],
    issues: [],
    snoozed_until: null,
    reboot_pending_since: null,
    reboot_required_since: null,
    held: { memory: 50, disks: {} },
    disks: [
        { mount: '/srv', used: 70 },
        { mount: '/', used: 50 },
    ],
};

const metrics: Heptapod.Addons.Servers.Data.ServerMetricsData = {
    server_id: 1,
    psi: true,
    waiting_share: 2,
    waiting_cause: 'io',
    waiting_line: 10,
    load_busy_share: 0,
    short: false,
    series: [],
    memory_peak: 60,
    disks: [],
};

const verdict = (
    resource: Verdict['resource'],
    kind: Verdict['kind'],
    extra: Partial<Verdict> = {},
): Verdict => ({
    resource,
    mount: null,
    kind,
    of_days: 14,
    percent: null,
    days: null,
    at: null,
    ...extra,
});

function lines(verdicts: Verdict[]) {
    cleanup();
    const { container } = render(
        <ServerSummaryStrip
            server={server}
            metrics={metrics}
            verdicts={verdicts}
        />,
    );
    return Array.from(container.querySelectorAll('li')).map(
        (item) => item.textContent,
    );
}

it('words each verdict under its resource: CPU and disk I/O under Waiting, memory under RAM, disk space under its mount', () => {
    expect(
        lines([
            verdict('cpu', 'short', { percent: 42 }),
            verdict('io', 'tight', { days: 13, at: '2026-11-26T02:00:00Z' }),
            verdict('memory', 'unused'),
            verdict('disk', 'over', { mount: '/', days: 14 }),
            verdict('disk', 'full_in', { mount: '/srv', days: 27 }),
        ]),
    ).toEqual([
        'CPU: short 42% of the time over 14 days',
        'Disk I/O: tight at peaks on 13 of 14 days, mostly around 02:00',
        'Memory: mostly unused over 14 days',
        // The fullest mount first.
        'Disk space /srv: full in about 27 days at the current rate',
        'Disk space /: over the threshold all day on 14 of 14 days',
    ]);
});

it('words the verdicts in German', async () => {
    await i18n.changeLanguage('de');
    expect(
        lines([
            verdict('cpu', 'unused', { of_days: 1 }),
            verdict('memory', 'tight', { days: 1, at: '2026-11-26T02:00:00Z' }),
            verdict('disk', 'full_in', { mount: '/srv', days: 1 }),
        ]),
    ).toEqual([
        'CPU: über 1 Tag kaum genutzt',
        'Arbeitsspeicher: an 1 von 14 Tagen in Spitzen knapp, meist gegen 02:00',
        'Speicherplatz /srv: bei der aktuellen Rate in etwa 1 Tag voll',
    ]);
});
