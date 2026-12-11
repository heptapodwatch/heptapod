import { cleanup, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type {
    Channel,
    SettingsPage,
} from '@/components/recipient-settings/model';
import Alerts from '@/pages/settings/alerts';

const auth = vi.hoisted(() => ({
    canManageChannels: true,
    canManageInstance: true,
}));
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    usePage: () => ({
        url: '/settings/alerts',
        props: { auth, timezone: 'UTC', mailMayOnlyBeLogged: false },
    }),
    router: { on: () => () => {}, reload: vi.fn(), flushAll: vi.fn() },
}));
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));
vi.mock('react-i18next', () => {
    const t = (key: string) => key;
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
beforeEach(() => {
    auth.canManageChannels = true;
    auth.canManageInstance = true;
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
    vi.unstubAllGlobals();
});

const channel = (id: number, label: string): Channel => ({
    id,
    channel: 'mail',
    label,
    address: `${label}@agency.example`,
    status: 'active',
    account_mail: false,
    locale: 'en',
    timezone: null,
    scope_client_id: null,
    scope_client_name: null,
    check_types: null,
    attention_reason: null,
    last_outcome: null,
    last_outcome_diagnosis: null,
    last_outcome_at: null,
    queued_count: 0,
    config: {},
    preferences: { outage: 'immediate' },
    defaults: null,
    system_locked: false,
    system_bypasses_pause: false,
    muted_site_ids: [],
    can_remove: true,
});
const recipient = (
    kind: Heptapod.Enums.RecipientKind,
    channels: Channel[],
    report: string[] | null = null,
): SettingsPage => ({
    recipient_kind: kind,
    recipient_id: kind === 'user' ? 1 : null,
    recipient_name: 'Studio',
    channels,
    grid: [{ category: 'outage', modes: ['immediate', 'off'] }],
    schedule: {
        quiet_start: null,
        quiet_end: null,
        quiet_weekends: false,
        digest_time: '08:00',
        digest_weekdays: null,
        timezone: 'Europe/Berlin',
    },
    muted_sites: [],
    site_count: 3,
    channel_types: [],
    check_types: [],
    timezones: ['UTC'],
    migration_report: report,
});
const relaxed: Heptapod.Data.Ui.AlertSensitivityData = {
    alert_after_minutes: 30,
    alert_recovery_checks: 3,
    alert_confirms_other_checks: true,
    alert_reminders: 'daily',
    inherited: false,
    preset: 'relaxed',
};
const sensitivity = {
    saved: relaxed,
    presets: [relaxed],
    bounds: {
        minutes_min: 2,
        minutes_max: 1440,
        stored_minutes_min: 1,
        stored_minutes_max: 10080,
        recovery_min: 1,
        recovery_max: 10,
    },
};
const sections = () =>
    Array.from(document.querySelectorAll('section h2')).map(
        (heading) => heading.textContent,
    );

it('shows an Owner the team channels, their own channels and the sensitivity, with one create shortcut and no Save bar', () => {
    render(
        <Alerts
            own={recipient('user', [channel(1, 'me')])}
            team={recipient('team', [channel(2, 'ops')], ['Moved a rule'])}
            sensitivity={sensitivity}
        />,
    );
    expect(sections()).toEqual([
        'alerts.team_channels',
        'alerts.your_channels',
        'alert_sensitivity.title',
    ]);
    const shortcut = document.querySelectorAll('[data-shortcut-create]');
    expect(shortcut).toHaveLength(1);
    expect(document.getElementById('team')!.contains(shortcut[0]!)).toBe(true);
    expect(document.querySelector('[data-form-actions]')).toBeNull();
    expect(
        within(document.getElementById('sensitivity')!).getByRole('button', {
            name: 'Change…',
        }),
    ).toBeTruthy();
    expect(
        screen.getByRole('button', {
            name: 'recipient_settings.migration.dismiss',
        }),
    ).toBeTruthy();
});

it('shows a Member only their own channels and the sensitivity as a sentence without Change…', () => {
    auth.canManageChannels = false;
    auth.canManageInstance = false;
    render(
        <Alerts
            own={recipient('user', [channel(1, 'me')])}
            team={null}
            sensitivity={sensitivity}
        />,
    );
    expect(sections()).toEqual([
        'alerts.your_channels',
        'alert_sensitivity.title',
    ]);
    expect(document.getElementById('team')).toBeNull();
    const shortcut = document.querySelectorAll('[data-shortcut-create]');
    expect(shortcut).toHaveLength(1);
    expect(document.getElementById('you')!.contains(shortcut[0]!)).toBe(true);
    const sensitivitySection = within(document.getElementById('sensitivity')!);
    expect(
        sensitivitySection.queryByRole('button', { name: 'Change…' }),
    ).toBeNull();
    expect(
        sensitivitySection.getByText('alert_sensitivity.set_by_team'),
    ).toBeTruthy();
});
