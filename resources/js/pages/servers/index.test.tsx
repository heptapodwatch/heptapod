import { listFilter } from '@/fixtures/list-filter';
import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import ServersIndex from '@/pages/servers/index';

const inertia = vi.hoisted(() => {
    window.matchMedia = vi.fn().mockReturnValue({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    return { url: '/servers?filter[search]=db', get: vi.fn(), poll: vi.fn() };
});

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: unknown }) => (
        <a href={href}>{children as never}</a>
    ),
    usePage: () => ({
        url: inertia.url,
        props: { timezone: 'UTC', features: [] },
    }),
    usePoll: inertia.poll,
    useForm: () => ({}),
    router: { on: () => () => {}, get: inertia.get },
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

function server(id: number): Heptapod.Addons.Servers.Data.ServerRowData {
    return {
        id,
        name: `web-${id}`,
        state: 'reporting',
        last_report_at: '2026-11-27T07:00:00Z',
        agent_version: '0.1.0',
        values: {
            observed_at: '2026-11-27T07:00:00Z',
            cores: 2,
            cpu_used_percent: 20,
            load_5: 1,
            memory_total_bytes: 1000,
            memory_available_bytes: 500,
            filesystems: [{ mount: '/', total_bytes: 1000, free_bytes: 500 }],
            uptime_seconds: 3600,
            reboot_required: null,
            updates_pending: null,
            updates_security: null,
            services: null,
        },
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
        held: { memory: 50, disks: { '/': 50 } },
        disks: [{ mount: '/', used: 50 }],
    };
}

function metrics(
    id: number,
    waiting = id,
): Heptapod.Addons.Servers.Data.ServerMetricsData {
    return {
        server_id: id,
        psi: true,
        waiting_share: waiting,
        waiting_cause: 'cpu',
        waiting_line: 10,
        load_busy_share: 0,
        short: false,
        series: [],
        memory_peak: 60,
        disks: [{ mount: '/', peak: 55, full_in_days: null }],
    };
}

function page(
    ids: number[],
    search: string | null,
    waiting: Record<number, number> = {},
    sort = 'status',
) {
    return (
        <ServersIndex
            servers={ids.map(server)}
            servers_pagination={{
                current_page: 1,
                per_page: 25,
                total: ids.length,
                last_page: 1,
                next_page_url: null,
                previous_page_url: null,
                page_name: 'servers_page',
            }}
            defaults={thresholds}
            filters={{
                search: listFilter('search', 'servers.list.search', {
                    value: search,
                }),
            }}
            sort={sort}
            metrics={ids.map((id) => metrics(id, waiting[id] ?? id))}
            waiting_line={10}
        />
    );
}

it('reloads the rows and their metrics together, on one cadence and after clearing a search', () => {
    const { rerender } = render(page([1], 'db'));
    expect(inertia.poll).toHaveBeenCalledWith(30_000, {
        only: ['servers', 'servers_pagination', 'metrics'],
    });

    fireEvent.click(
        screen.getAllByRole('button', { name: 'Clear filters' })[0]!,
    );
    const visit = inertia.get.mock.lastCall?.[2] as { only: string[] };
    expect(visit.only).toEqual(expect.arrayContaining(['servers', 'metrics']));

    // The response: every server of the cleared list arrives with its metrics, and every row shows them.
    inertia.url = '/servers';
    rerender(page([1, 2, 3], null));
    expect(
        Array.from(document.querySelectorAll('tbody tr')).map((row) => [
            within(row as HTMLElement).getByText(/^web-\d$/).textContent,
            within(row as HTMLElement).queryAllByRole('img', {
                name: /^RAM: peak 60 %/,
            }).length,
        ]),
    ).toEqual([
        ['web-1', 1],
        ['web-2', 1],
        ['web-3', 1],
    ]);
});

it('holds the shown rows and their values while a poll reorders them, and updates values in place while the order stays', () => {
    inertia.url = '/servers?sort=waiting';
    const shown = () =>
        Array.from(document.querySelectorAll('tbody tr')).map(
            (row) =>
                [
                    within(row as HTMLElement).getByText(/^web-\d$/)
                        .textContent,
                    within(row as HTMLElement).getByText(/%$/).textContent,
                ] as const,
        );
    const { rerender } = render(
        page([1, 2], null, { 1: 20, 2: 10 }, 'waiting'),
    );

    // Same order, new values: shown at once, nothing pending.
    rerender(page([1, 2], null, { 1: 25, 2: 12 }, 'waiting'));
    expect(shown()).toEqual([
        ['web-1', '25%'],
        ['web-2', '12%'],
    ]);
    expect(screen.queryByRole('button', { name: /new change/ })).toBeNull();

    // web-2 now waits more and sorts first: the old order keeps its old values until Apply.
    rerender(page([2, 1], null, { 1: 5, 2: 30 }, 'waiting'));
    expect(shown()).toEqual([
        ['web-1', '25%'],
        ['web-2', '12%'],
    ]);
    fireEvent.click(screen.getByRole('button', { name: '1 new change ↑' }));
    expect(shown()).toEqual([
        ['web-2', '30%'],
        ['web-1', '5%'],
    ]);
});

it('shows a dash, not the newest sample, for a server without samples in the 24 hours', () => {
    inertia.url = '/servers?sort=memory';
    render(
        <ServersIndex
            {...page([1], null, {}, 'memory').props}
            metrics={[
                {
                    ...metrics(1),
                    waiting_share: null,
                    psi: false,
                    load_busy_share: null,
                    memory_peak: null,
                    disks: [{ mount: '/', peak: null, full_in_days: null }],
                },
            ]}
        />,
    );
    const row = document.querySelector('tbody tr') as HTMLElement;
    // Waiting and RAM peak: no number; disk used is the newest sample, without a 24-hour peak marker.
    expect(
        within(row).getAllByText('No samples in the last 24 hours'),
    ).toHaveLength(2);
    expect(within(row).queryByRole('img', { name: /^RAM:/ })).toBeNull();
    expect(
        within(row).getByRole('img', {
            name: 'Disk /: 50 % used, no samples in the last 24 hours, alert at 90 %',
        }),
    ).toBeTruthy();
});
