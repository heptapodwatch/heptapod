import { router } from '@inertiajs/react';
import type { Visit } from '@inertiajs/core';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import Instance from '@/pages/settings/instance';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    usePage: () => ({ props: { timezone: 'UTC', locale: 'en' } }),
}));
vi.mock('react-i18next', () => {
    const t = (key: string) => key;
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));
beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

// One Owner's tab as it loaded, with servers off; another Owner may have switched them on since.
const instancePage: Heptapod.Data.Ui.InstanceSettingsData = {
    name: 'Heptapod',
    mail_design: 'branded',
    timezone: 'UTC',
    timezones: ['UTC'],
    url: 'https://monitor.example.test',
    smtp: {
        host: null,
        port: null,
        scheme: null,
        username_configured: false,
        password_configured: false,
    },
    mailer: 'smtp',
    mail_log_only: false,
    from_name: 'Heptapod',
    from_address: 'monitor@example.test',
    heartbeat_configured: false,
    last_external_ping: null,
    health_url: 'https://monitor.example.test/up',
    defaults: { editable: false, source: 'check definitions' },
    retention_editable: false,
    retention: {
        keep_all_backups_for_days: 7,
        keep_daily_backups_for_days: 16,
        keep_weekly_backups_for_weeks: 8,
        keep_monthly_backups_for_months: 4,
        keep_yearly_backups_for_years: 2,
        delete_oldest_backups_when_using_more_megabytes_than: 5000,
    },
    feature_toggles: [
        {
            feature: 'deploys',
            enabled: false,
            label_key: 'instance.deploys.label',
            description_key: 'instance.deploys.description',
        },
    ],
    ai_connections: true,
    canary_mail_endpoint: null,
    canary_mail_address: null,
    canary_mail_secret_set: false,
};

const submitted = async (change: () => void) => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    render(
        <Instance
            instancePage={instancePage}
            connections={[]}
            connections_pagination={{
                current_page: 1,
                per_page: 50,
                total: 0,
                last_page: 1,
                next_page_url: null,
                previous_page_url: null,
                page_name: 'ai_connections_page',
            }}
        />,
    );
    change();
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    });
    expect(visit).toHaveBeenCalledOnce();
    const [, options] = visit.mock.lastCall ?? [];
    return (options as Partial<Visit>).data;
};

it('sends the AI connections choice only when it changed here', async () => {
    const data = await submitted(() =>
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'instance.ai_connections.label',
            }),
        ),
    );

    expect(data).toEqual({
        name: 'Heptapod',
        timezone: 'UTC',
        ai_connections: false,
    });
});

it('sends no feature toggle when only the name changed, so a stale tab keeps the other Owner’s switch', async () => {
    const data = await submitted(() =>
        fireEvent.change(screen.getByLabelText('Name'), {
            target: { value: 'Renamed' },
        }),
    );

    expect(data).toEqual({ name: 'Renamed', timezone: 'UTC' });
});

it('sends only the toggle changed in this tab', async () => {
    const data = await submitted(() =>
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'instance.deploys.label',
            }),
        ),
    );

    expect(data).toEqual({
        name: 'Heptapod',
        timezone: 'UTC',
        features: { deploys: true },
    });
});
