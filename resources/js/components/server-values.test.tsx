import { cleanup, render } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { ServerFacts, ServerStateBadge } from '@/components/server-values';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));

afterEach(cleanup);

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

function server(load5: number): Heptapod.Addons.Servers.Data.ServerRowData {
    return {
        id: 1,
        name: 'web-1',
        state: 'reporting',
        last_report_at: '2026-10-21T12:00:00Z',
        agent_version: '0.1.0',
        values: values(load5),
        thresholds,
        ignored_mounts: [],
        ignored_services: [],
        site_count: 0,
        hostname: 'web-1',
        agent_os: 'linux',
        agent_arch: 'amd64',
        agent_distro: 'Debian 13',
        agent_kernel: '6.12',
        ips: [],
        issues: [],
        snoozed_until: null,
        reboot_pending_since: null,
        reboot_required_since: null,
        held: { memory: null, disks: {} },
        disks: [],
    };
}

/** One sample of a 4-vCPU server. */
function values(load5: number): Heptapod.Addons.Servers.Data.ServerValuesData {
    return {
        observed_at: '2026-10-21T12:00:00Z',
        cores: 4,
        cpu_used_percent: 23,
        load_5: load5,
        memory_total_bytes: 100,
        memory_available_bytes: 50,
        filesystems: [{ mount: '/', total_bytes: 100, free_bytes: 50 }],
        uptime_seconds: 3600,
        reboot_required: null,
        updates_pending: null,
        updates_security: null,
        services: null,
    };
}

it('says a known 0 security updates and leaves an unknown count out', () => {
    const facts = (security: number | null) => {
        cleanup();
        render(
            <ServerFacts
                values={{
                    ...values(1),
                    updates_pending: 51,
                    updates_security: security,
                }}
            />,
        );
        return document.body.textContent;
    };
    expect(facts(0)).toContain('51 updates, 0 security');
    expect(facts(3)).toContain('51 updates, 3 security');
    expect(facts(null)).toContain('51 updates');
    expect(facts(null)).not.toContain('security');
});

it('names the first open issue in the state badge in the Failed colour, counts the others, shows No report as a Check error and a long pending reboot as a Warning below both', () => {
    vi.useFakeTimers({ now: Date.parse('2026-10-21T12:00:00Z') });
    const issue = (
        kind: Heptapod.Addons.Servers.ServerIssueKind,
        scope = '',
    ): Heptapod.Addons.Servers.Data.ServerIssueData => ({
        id: 1,
        kind,
        scope,
        opened_at: '2026-10-21T11:45:00Z',
        values: {},
    });
    const badge = (row: Heptapod.Addons.Servers.Data.ServerRowData) => {
        cleanup();
        render(<ServerStateBadge server={row} />);
        const element = document.querySelector('[data-state]');
        return [element?.getAttribute('data-state'), element?.textContent];
    };
    expect(
        badge({
            ...server(9),
            issues: [issue('disk_full', '/'), issue('load_high')],
        }),
    ).toEqual(['failed', 'Disk almost full +1']);
    expect(
        badge({
            ...server(1),
            state: 'no_report',
            issues: [issue('no_report')],
        }),
    ).toEqual(['check-error', 'No report']);
    expect(badge(server(1))).toEqual(['ok', 'Reporting']);
    // Whole days since it started: 14 days and 23 hours read as 14.
    const pending = {
        ...server(1),
        reboot_pending_since: '2026-10-06T13:00:00Z',
        reboot_required_since: '2026-10-06T13:00:00Z',
    };
    expect(badge(pending)).toEqual(['warning', 'Reboot pending for 14 days']);
    expect(badge({ ...pending, issues: [issue('load_high')] })).toEqual([
        'failed',
        'High load',
    ]);
    vi.useRealTimers();
});
