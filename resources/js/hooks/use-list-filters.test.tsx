import { mergeDataIntoQueryString } from '@inertiajs/core';
import type { RequestPayload } from '@inertiajs/core';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { clientPagination } from '@/components/list-footer';
import { listFilter } from '@/fixtures/list-filter';
import ClientsIndex from '@/pages/clients/index';
import IncidentsIndex from '@/pages/incidents/index';
import MaintenanceIndex from '@/pages/maintenance/index';
import ServersIndex from '@/pages/servers/index';
import SitesIndex from '@/pages/sites/index';
import RunsIndex from '@/pages/system/runs';

// Every filtered list visits its own URL through the same filter hook: what the server reads is pinned here per list.
const visits = vi.hoisted(() => {
    window.matchMedia = vi.fn().mockReturnValue({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    return [] as [string, RequestPayload | undefined][];
});
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    Link: ({
        prefetch: _prefetch,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean }) => <a {...props} />,
    usePage: () => ({
        url: '/',
        props: { timezone: 'UTC', features: [], exportRowLimit: 10000 },
    }),
    usePoll: () => {},
    // No response arrives: every visit below happens before the previous one's answer.
    router: {
        on: () => () => {},
        get: (url: string, data?: RequestPayload) => visits.push([url, data]),
        visit: vi.fn(),
        reload: vi.fn(),
        replace: vi.fn(),
    },
}));
vi.mock('react-i18next', () => {
    const t = (key: string) => key;
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));
vi.mock('@/hooks/use-live', () => ({
    useLiveReload: () => vi.fn(),
    useLive: () => undefined,
}));
vi.mock('@laravel/echo-react', () => ({
    useConnectionStatus: () => 'connected',
}));
beforeEach(() => {
    visits.length = 0;
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
    Element.prototype.scrollIntoView = vi.fn();
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

/** The URLs the list visited, decoded, as the browser's address bar shows them. */
const urls = () =>
    visits.map(([url, data]) =>
        decodeURIComponent(mergeDataIntoQueryString('get', url, data ?? {})[0]),
    );
const options = (...values: string[]) =>
    values.map((value) => ({ value, label: value }));
const pagination = clientPagination(1, 25, 1);
const chooseSelect = (label: string, option: string) => {
    fireEvent.keyDown(screen.getByRole('combobox', { name: label }), {
        key: 'Enter',
    });
    fireEvent.keyDown(screen.getByRole('option', { name: option }), {
        key: 'Enter',
    });
};
const clearFilters = () =>
    fireEvent.click(
        screen.getAllByRole('button', { name: 'Clear filters' })[0]!,
    );

it('Incidents: nests the filters, keeps the sort and sends no default', () => {
    render(
        <IncidentsIndex
            incidents={[]}
            sort="state"
            filters={{
                status: listFilter('segmented', 'Status', {
                    default: 'all',
                    value: 'open',
                    options: options('all', 'open', 'resolved'),
                }),
                period: listFilter('select', 'Time range', {
                    default: '30d',
                    options: options('30d', 'all'),
                }),
            }}
            incidents_pagination={pagination}
            open_count={0}
            types={['site']}
            summary={{
                count: 0,
                total_duration_seconds: 0,
                median_duration_seconds: null,
            }}
        />,
    );
    fireEvent.click(screen.getByRole('radio', { name: 'resolved' }));
    chooseSelect('Time range', 'all');
    clearFilters();
    expect(urls()).toEqual([
        '/incidents?filter[status]=resolved&sort=state',
        // The second change keeps the first, which no response has confirmed yet.
        '/incidents?filter[status]=resolved&filter[period]=all&sort=state',
        '/incidents?sort=state',
    ]);
});

it('Clients: nests the filters, keeps the sort and sends no default', () => {
    render(
        <ClientsIndex
            clients={[]}
            clients_pagination={pagination}
            filters={{
                search: listFilter('search', 'Search clients'),
                state: listFilter('segmented', 'Client state', {
                    default: 'all',
                    value: 'active',
                    options: options('all', 'active', 'archived'),
                }),
            }}
            sort="status"
            can_manage={false}
        />,
    );
    fireEvent.click(screen.getByRole('radio', { name: 'archived' }));
    clearFilters();
    expect(urls()).toEqual([
        '/clients?filter[state]=archived&sort=status',
        '/clients?sort=status',
    ]);
});

it('Sites: nests the filters and keeps the sort', () => {
    render(
        <SitesIndex
            sites={[]}
            sites_history={[]}
            clients={[]}
            tags={[]}
            summary={{ total: 0, attention: 0, paused: 0, clients: 0 }}
            can_create={false}
            sort="attention"
            filters={{
                search: listFilter('search', 'Search sites', { value: 'api' }),
                attention: listFilter('chip', 'Needs attention', {
                    value: '1',
                }),
            }}
            sites_pagination={pagination}
            tiles={{
                sites: 1,
                ok: 0,
                down: 0,
                check_errors: 0,
                warning: 0,
                pending: 0,
                paused: 0,
                open_incidents: 0,
                uptime: null,
                certificates_expiring: 0,
                cron_jobs_failing: 0,
                failed: 0,
                maintenance: 0,
                disabled: 0,
                unavailable: 0,
            }}
            advisory_packages={[]}
            more_advisory_packages={false}
            site_deploys={[]}
        />,
    );
    fireEvent.click(
        screen.getByRole('button', { name: 'Clear :label filter' }),
    );
    clearFilters();
    expect(urls()).toEqual([
        '/sites?filter[search]=api&sort=attention',
        '/sites?sort=attention',
    ]);
});

it('Servers: nests the filters and keeps the sort', () => {
    render(
        <ServersIndex
            servers={[]}
            servers_pagination={pagination}
            defaults={{
                disk_percent: 90,
                disk_minutes: 15,
                mounts: [],
                memory_percent: 90,
                memory_minutes: 10,
                load_per_core: 2,
                load_minutes: 15,
                no_report_minutes: 2,
                reboot_pending_days: 14,
            }}
            filters={{
                search: listFilter('search', 'servers.list.search', {
                    value: 'db',
                }),
                state: listFilter('select', 'Status', {
                    empty_label: 'servers.list.all_states',
                    options: options('down', 'ok'),
                }),
            }}
            sort="status"
            metrics={[]}
            waiting_line={10}
        />,
    );
    chooseSelect('Status', 'down');
    clearFilters();
    expect(urls()).toEqual([
        '/servers?filter[search]=db&filter[state]=down&sort=status',
        '/servers?sort=status',
    ]);
});

it('Maintenance: sends flat filters and no default', () => {
    render(
        <MaintenanceIndex
            windows={[]}
            windows_pagination={clientPagination(1, 50, 0)}
            filters={{
                state: listFilter('segmented', 'Window state', {
                    default: 'all',
                    options: options('all', 'active', 'planned', 'done'),
                }),
                site_id: listFilter('chip', 'Site', {
                    value: '8',
                    display: 'API',
                }),
            }}
            can_manage={false}
            timezones={['UTC']}
            tags={[]}
            window_clients={[]}
        />,
    );
    fireEvent.click(
        screen.getByRole('button', { name: 'Clear :label filter' }),
    );
    fireEvent.click(screen.getByRole('radio', { name: 'planned' }));
    clearFilters();
    expect(urls()).toEqual([
        '/maintenance',
        '/maintenance?state=planned',
        '/maintenance',
    ]);
});

it('Runs: sends flat filters and no default', () => {
    render(
        <RunsIndex
            current={[]}
            queued_more={0}
            finished={[]}
            runs={[]}
            next_cursor={null}
            filters={{
                type: listFilter('select', 'Check type', {
                    value: 'uptime',
                    options: options('uptime', 'dns'),
                }),
                period: listFilter('segmented', 'History time range', {
                    default: '24h',
                    options: options('24h', '7d'),
                    slot: 'history-range',
                }),
            }}
            before={null}
            per_page={50}
            attempt_retention_days={7}
        />,
    );
    fireEvent.click(screen.getByRole('radio', { name: '7d' }));
    clearFilters();
    expect(urls()).toEqual([
        '/system/runs?type=uptime&period=7d',
        '/system/runs',
    ]);
});
