import { cleanup, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { AlertingNotices } from '@/components/alerting-notices';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Link: ({
        prefetch: _prefetch,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean }) => <a {...props} />,
    usePage: () => page,
}));
vi.mock('react-i18next', () => {
    const t = (key: string) => key;
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});

afterEach(cleanup);

const health = (changes: Record<string, unknown>) => ({
    status: 'ok',
    dispatcher_at: '2026-12-10T10:00:00+00:00',
    site_count: 3,
    active_checks: 9,
    notifications_covered: true,
    ...changes,
});
const show = (props: Record<string, unknown>) => {
    page.props = {
        timezone: 'UTC',
        auth: { canManageChannels: true },
        notificationAttention: [],
        overallHealth: health({}),
        ...props,
    };
    return render(<AlertingNotices />);
};

it('shows nothing while alerts have a route, checks run and every channel works', () => {
    expect(show({}).container.textContent).toBe('');
});

it('warns that no monitored check has an alert route and leads to the team channels', () => {
    show({ overallHealth: health({ notifications_covered: false }) });
    expect(
        screen.getByText('No monitored check has an alert route.'),
    ).toBeTruthy();
    expect(screen.getByRole('link').getAttribute('href')).toBe(
        '/settings/notifications/team',
    );
});

it('warns that paused is not fine when no check is active, not that alerts have no route', () => {
    show({
        overallHealth: health({
            active_checks: 0,
            notifications_covered: false,
        }),
    });
    expect(screen.getByText('Paused is not the same as fine.')).toBeTruthy();
    expect(
        screen.queryByText('No monitored check has an alert route.'),
    ).toBeNull();
});

it('names each channel that needs attention; a member is led to their own channels', () => {
    show({
        auth: { canManageChannels: false },
        notificationAttention: [
            { label: 'Ops mail', reason: 'Not verified' },
            { label: 'Slack', reason: 'Last delivery failed' },
        ],
    });
    expect(
        screen.getByText(
            'Ops mail: Not verified · Slack: Last delivery failed',
        ),
    ).toBeTruthy();
    expect(screen.getByRole('link').getAttribute('href')).toBe(
        '/settings/notifications',
    );
});

it('says that monitoring is not current when the dispatcher stopped, and holds the route warning back', () => {
    show({
        overallHealth: health({
            status: 'down',
            notifications_covered: false,
        }),
    });
    expect(screen.getByText('Monitoring is not current.')).toBeTruthy();
    expect(
        screen.queryByText('No monitored check has an alert route.'),
    ).toBeNull();
});
