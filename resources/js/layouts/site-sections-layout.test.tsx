import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { I18nextProvider } from 'react-i18next';
import { SidebarProvider } from '@/components/ui/sidebar';
import { TooltipProvider } from '@/components/ui/tooltip';
import { clients, sites } from '@/fixtures/design';
import i18n from '@/lib/i18n';
import { SiteSectionsLayout } from './site-sections-layout';

type Check = Heptapod.Data.Ui.CheckStripData;

const listeners = new Map<string, ((event: unknown) => void)[]>();
vi.mock('@inertiajs/react', () => ({
    Link: ({
        prefetch: _prefetch,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean }) => <a {...props} />,
    router: {
        on: (name: string, listener: (event: unknown) => void) => {
            listeners.set(name, [...(listeners.get(name) ?? []), listener]);
            return () =>
                listeners.set(
                    name,
                    (listeners.get(name) ?? []).filter(
                        (item) => item !== listener,
                    ),
                );
        },
    },
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));

function emit(name: string, detail: unknown) {
    act(() =>
        (listeners.get(name) ?? []).forEach((listener) => listener({ detail })),
    );
}

function Wrapper({ children }: { children: ReactNode }) {
    return (
        <I18nextProvider i18n={i18n}>
            <TooltipProvider>
                <SidebarProvider>{children}</SidebarProvider>
            </TooltipProvider>
        </I18nextProvider>
    );
}

function part(key: string, params: Record<string, string | number>) {
    return {
        key,
        params,
        labels: {},
        shortKey: null,
        trusted: [],
        lists: {},
        untrusted: {},
    };
}

function presentation(
    parts: ReturnType<typeof part>[],
): Heptapod.Contracts.CheckRunPresentationData {
    return {
        parts,
        changes: [],
        details: [],
        explanation: null,
        history_label: null,
        names_check: false,
        headline_limit: 2,
        headline_count: parts.length,
        more_reasons: 0,
    };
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
        summary_params: {},
        presentation: null,
        ...changes,
    };
}

const uptime = check(1, {
    key: 'uptime',
    label_key: 'checks.uptime.label',
    state: 'ok',
    result: 'succeeded',
});
const certificate = check(2, {
    key: 'certificate_health',
    label_key: 'checks.certificate_health.label',
    state: 'warning',
    result: 'warning',
    presentation: presentation([
        part('causes.certificate_expiry', { days: 9, count: 9 }),
    ]),
});
const brokenLinks = check(3, {
    key: 'broken_links',
    label_key: 'checks.broken_links.label',
    state: 'failed',
    result: 'failed',
    presentation: presentation([
        part('broken_links.presentation.internal', { count: 3 }),
        part('broken_links.presentation.external', { count: 12 }),
    ]),
});
const domain = check(4, {
    key: 'domain',
    label_key: 'checks.domain.label',
    state: 'warning',
    result: 'warning',
    presentation: presentation([
        part('checks.presentation.domain_expires', {
            date: '2026-12-11T20:26:12+00:00',
        }),
    ]),
});
// A count that is not a total of the issues: the rail shows the state word, not a number.
const sitemap = check(5, {
    key: 'sitemap',
    label_key: 'checks.sitemap.label',
    state: 'failed',
    result: 'failed',
    summary_params: { count: 4 },
});
const dns = check(6, {
    key: 'dns',
    label_key: 'checks.dns.label',
    state: 'ok',
    result: 'succeeded',
    freshness_suppressed_by: 'uptime_error',
});

function layout(
    rows: Check[],
    value = '3',
    state: Check['state'] = sites[0]!.state,
) {
    return (
        <SiteSectionsLayout
            site={{ ...sites[0]!, state, checks: rows }}
            client={clients[0]!}
            checks={rows}
            value={value}
            maintenance={null}
        >
            <div>Check body</div>
        </SiteSectionsLayout>
    );
}

/** The rail entries' text: the site row (avatar initial, name, host), the checks, Settings. */
function railLinks() {
    return [
        ...screen
            .getAllByRole('navigation', { name: 'Site sections' })[0]!
            .querySelectorAll('[data-sidebar="menu-button"]'),
    ].map((link) => link.textContent);
}

const siteRow = 'Sshop.acme.exampleshop.acme.example';

beforeEach(async () => {
    await i18n.changeLanguage('en');
});
afterEach(() => {
    cleanup();
    listeners.clear();
});

it('groups checks by attention with truthful short states and one announcement per state', () => {
    render(layout([uptime, certificate, brokenLinks, domain, sitemap, dns]), {
        wrapper: Wrapper,
    });

    // Failed before Warning, then no current data; canonical order inside a severity.
    expect(railLinks()).toEqual([
        siteRow,
        'SitemapFailed',
        'Broken links15 broken',
        'CertificateExpires in 9 days',
        'DomainExpires Dec 11, 2026',
        'DNSNo current data',
        'UptimeUp',
    ]);
    expect(
        screen
            .getByRole('link', { name: /Broken links/ })
            .getAttribute('aria-current'),
    ).toBe('page');
    // Every entry's name starts with its state word; a short state that only repeats it is not announced again.
    expect(
        screen.getByRole('link', { name: /^Failed\s*Sitemap$/ }).textContent,
    ).toBe('SitemapFailed');
    // A count is not the state word, so it is read after the name.
    expect(
        screen.getByRole('link', {
            name: /^Failed\s*Broken links\s*15 broken$/,
        }),
    ).not.toBeNull();
    expect(
        within(screen.getByRole('link', { name: /Broken links/ })).getByRole(
            'img',
            { name: 'Failed' },
        ),
    ).not.toBeNull();
    // From lg up the list is the only navigation: no picker beside it.
    expect(
        screen.queryByRole('button', { name: /^Site sections:/ }),
    ).toBeNull();
});

it('shows a picker in place of the list below lg; it opens the same sections in a drawer', () => {
    const matchMedia = window.matchMedia;
    window.matchMedia = ((query: string) => ({
        matches: !query.includes('min-width: 1024px'),
        addEventListener() {},
        removeEventListener() {},
    })) as unknown as typeof window.matchMedia;
    try {
        render(layout([uptime, certificate, brokenLinks]), {
            wrapper: Wrapper,
        });
        // One navigation at a time: the list is not in the page beside the picker.
        expect(
            screen.queryByRole('navigation', { name: 'Site sections' }),
        ).toBeNull();
        fireEvent.click(
            screen.getByRole('button', { name: /^Site sections:/ }),
        );
    } finally {
        window.matchMedia = matchMedia;
    }
    expect(
        within(screen.getByRole('dialog')).getByRole('navigation', {
            name: 'Site sections',
        }),
    ).not.toBeNull();
});

it('moves only the check this tab wrote to and never moves foreign changes or new arrivals', () => {
    const { rerender } = render(layout([uptime, certificate, brokenLinks]), {
        wrapper: Wrapper,
    });
    const initial = [
        siteRow,
        'Broken links15 broken',
        'CertificateExpires in 9 days',
        'UptimeUp',
    ];
    expect(railLinks()).toEqual(initial);

    // A foreign recovery changes the state in place; the check keeps its group.
    const recovered = {
        ...brokenLinks,
        state: 'ok' as const,
        result: 'succeeded' as const,
        presentation: null,
    };
    rerender(layout([uptime, certificate, recovered]));
    expect(railLinks()).toEqual([
        siteRow,
        'Broken linksOK',
        'CertificateExpires in 9 days',
        'UptimeUp',
    ]);

    // A check that arrives on a refresh goes to the end of its group once and stays there.
    const failedDns = check(6, {
        key: 'dns',
        label_key: 'checks.dns.label',
        state: 'failed',
        result: 'failed',
    });
    rerender(layout([failedDns, uptime, certificate, recovered]));
    rerender(layout([failedDns, uptime, certificate, recovered]));
    const withArrival = [
        siteRow,
        'Broken linksOK',
        'CertificateExpires in 9 days',
        'DNSFailed',
        'UptimeUp',
    ];
    expect(railLinks()).toEqual(withArrival);

    // A run requested here moves nothing when it is accepted; its result moves on the next visit.
    emit('before', {
        visit: {
            id: 'run',
            method: 'post',
            url: new URL('http://h/sites/1/checks/2/run'),
        },
    });
    emit('success', { visitId: 'run' });
    expect(railLinks()).toEqual(withArrival);

    // This tab turns Certificate off while a foreign Uptime outage arrives in the same response:
    // only Certificate moves (Off, last in Other checks); Uptime stays where it was.
    emit('before', {
        visit: {
            id: 'off',
            method: 'post',
            url: new URL('http://h/sites/1/checks/2/disable'),
        },
    });
    const off = { ...certificate, enabled: false, state: 'disabled' as const };
    const down = {
        ...uptime,
        state: 'down' as const,
        result: 'failed' as const,
    };
    rerender(layout([failedDns, down, off, recovered]));
    emit('success', { visitId: 'off' });
    expect(railLinks()).toEqual([
        siteRow,
        'Broken linksOK',
        'DNSFailed',
        'UptimeDown',
        'CertificateOff',
    ]);

    // A write to another site's check is not this rail's own change.
    emit('before', {
        visit: {
            id: 'other',
            method: 'post',
            url: new URL('http://h/sites/99/checks/3/snooze'),
        },
    });
    emit('success', { visitId: 'other' });
    expect(railLinks()).toEqual([
        siteRow,
        'Broken linksOK',
        'DNSFailed',
        'UptimeDown',
        'CertificateOff',
    ]);
});

it('lists every check of a paused site in its canonical order, and regroups them when this tab resumes it', () => {
    const { rerender } = render(
        layout([uptime, certificate, brokenLinks], '3', 'paused'),
        { wrapper: Wrapper },
    );
    // Silenced: nothing needs attention, as on the site page and Status.
    expect(screen.queryByText(/Needs attention/)).toBeNull();
    expect(railLinks()).toEqual([
        siteRow,
        'UptimeUp',
        'CertificateExpires in 9 days',
        'Broken links15 broken',
    ]);

    emit('before', {
        visit: {
            id: 'resume',
            method: 'post',
            url: new URL('http://h/sites/1/resume'),
        },
    });
    rerender(layout([uptime, certificate, brokenLinks], '3', 'failed'));
    emit('success', { visitId: 'resume' });
    expect(screen.getByText(/Needs attention/)).not.toBeNull();
    expect(railLinks()).toEqual([
        siteRow,
        'Broken links15 broken',
        'CertificateExpires in 9 days',
        'UptimeUp',
    ]);
});

it('makes the site row the entry to the site page, current while it is open', () => {
    render(layout([uptime], 'site'), { wrapper: Wrapper });

    const row = screen.getAllByRole('link', {
        name: /shop\.acme\.example/,
    })[0]!;
    expect(row.getAttribute('href')).toBe(`/sites/${sites[0]!.id}`);
    expect(row.getAttribute('aria-current')).toBe('page');
    // Settings is not a rail entry: it opens from the gear in the site page's header.
    expect(railLinks()).toEqual([siteRow, 'UptimeUp']);
});
