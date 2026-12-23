// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { ServerServicesCard } from '@/components/server-services';

const patch = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    router: { patch },
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));
vi.mock('react-i18next', () => {
    const t = (key: string) => key;
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
afterEach(cleanup);

type Services = Heptapod.Addons.Servers.Data.ServerValuesData['services'];

function server(
    services: Services,
): Heptapod.Addons.Servers.Data.ServerRowData {
    return {
        id: 7,
        name: 'web-1',
        state: 'reporting',
        last_report_at: '2026-10-21T12:00:00Z',
        agent_version: '0.45.0',
        values: {
            observed_at: '2026-10-21T12:00:00Z',
            cores: 4,
            cpu_used_percent: 23,
            load_5: 1,
            memory_total_bytes: 100,
            memory_available_bytes: 50,
            filesystems: [{ mount: '/', total_bytes: 100, free_bytes: 50 }],
            uptime_seconds: 3600,
            reboot_required: null,
            updates_pending: null,
            updates_security: null,
            services,
        },
        thresholds: {
            disk_percent: 90,
            disk_minutes: 15,
            mounts: [],
            memory_percent: 80,
            memory_minutes: 10,
            load_per_core: 2,
            load_minutes: 15,
            no_report_minutes: 5,
            reboot_pending_days: 14,
        },
        ignored_mounts: ['/boot/efi'],
        ignored_services: ['snapd.service'],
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

it('never shows unknown services as no failed service', () => {
    const view = render(
        <ServerServicesCard
            server={server(null)}
            services={[]}
            upgrade="run"
        />,
    );
    expect(screen.queryByText('servers.services.none')).toBeNull();
    expect(screen.getByText('servers.services.unknown')).toBeTruthy();
    expect(screen.getByText('run')).toBeTruthy();

    view.rerender(
        <ServerServicesCard server={server([])} services={[]} upgrade="run" />,
    );
    expect(screen.getByText('servers.services.none')).toBeTruthy();
    expect(screen.queryByText('run')).toBeNull();
});

it('ignores a service from its row and keeps the other settings of the server', () => {
    render(
        <ServerServicesCard
            server={server([])}
            services={[
                {
                    unit: 'web-api.service',
                    state: 'failed',
                    since: '2026-10-21T11:00:00Z',
                    restarts: 0,
                    timer: false,
                    ignored: false,
                    issue_opened_at: null,
                },
            ]}
            upgrade={null}
        />,
    );
    fireEvent.click(
        screen.getByRole('button', { name: 'servers.services.ignore' }),
    );
    expect(patch).toHaveBeenCalledWith(
        '/servers/7',
        expect.objectContaining({
            ignored_services: ['snapd.service', 'web-api.service'],
            ignored_mounts: ['/boot/efi'],
            memory_percent: 80,
            no_report_minutes: 5,
        }),
        expect.anything(),
    );
});
