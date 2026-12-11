import { cleanup, render, screen, within } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { I18nextProvider } from 'react-i18next';
import { SiteAttention } from '@/components/site-attention';
import { TooltipProvider } from '@/components/ui/tooltip';
import { sites } from '@/fixtures/design';
import i18n from '@/lib/i18n';

type Check = Heptapod.Data.Ui.CheckStripData;

// The site layout this card shares its rules with reads the viewport when it loads.
vi.hoisted(() => {
    window.matchMedia = vi.fn().mockReturnValue({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
});

vi.mock('@inertiajs/react', () => ({
    Link: ({
        prefetch: _prefetch,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean }) => <a {...props} />,
    router: { on: () => () => {} },
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));

function Wrapper({ children }: { children: ReactNode }) {
    return (
        <I18nextProvider i18n={i18n}>
            <TooltipProvider>{children}</TooltipProvider>
        </I18nextProvider>
    );
}

const base = sites[0]!.checks[0]!;
function check(id: number, changes: Partial<Check>): Check {
    return {
        ...base,
        id,
        enabled: true,
        not_fresh: false,
        freshness_suppressed_by: null,
        snoozed_until: null,
        unavailable_reason: null,
        pending_recheck: false,
        summary: null,
        summary_params: {},
        presentation: null,
        open_incident_started_at: null,
        ...changes,
    };
}

const failed = check(1, {
    key: 'sitemap',
    label_key: 'checks.sitemap.label',
    state: 'failed',
    result: 'failed',
});
// The last result was good, but it is old: the check has no current data.
const stale = check(2, {
    key: 'dns',
    label_key: 'checks.dns.label',
    state: 'ok',
    result: 'succeeded',
    not_fresh: true,
});
const fine = check(3, {
    key: 'uptime',
    label_key: 'checks.uptime.label',
    state: 'ok',
    result: 'succeeded',
});

const show = (state: Heptapod.Enums.SiteStatus, checks: Check[]) =>
    render(<SiteAttention site={{ ...sites[0]!, state, checks }} />, {
        wrapper: Wrapper,
    });

beforeEach(async () => {
    await i18n.changeLanguage('en');
});
afterEach(cleanup);

it('lists the checks that need attention, worst first, and leaves the fine ones out', () => {
    show('failed', [fine, stale, failed]);
    const rows = screen.getAllByRole('listitem');
    expect(rows.map((row) => row.textContent)).toHaveLength(2);
    expect(rows[0]!.textContent).toContain('Sitemap');
    expect(rows[1]!.textContent).toContain('DNS');
});

it("never calls a check without current data OK: it gets the rail entry's shape and word", () => {
    show('ok', [stale]);
    const row = screen.getByRole('listitem');
    expect(within(row).queryByText('OK')).toBeNull();
    expect(row.textContent).toContain(i18n.t('freshness.not_fresh'));
    expect(row.querySelector('[data-state="check-error"]')).not.toBeNull();
});

it('shows nothing on a paused site or one in maintenance: a silenced site needs nobody', () => {
    for (const state of ['paused', 'maintenance'] as const) {
        const { container } = show(state, [failed, stale]);
        expect(container.textContent).toBe('');
        cleanup();
    }
});
