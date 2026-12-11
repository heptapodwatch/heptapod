import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import type { ComponentProps } from 'react';
import { TooltipProvider } from '@/components/ui/tooltip';
import { IncidentBlock } from '@/components/incident-block';
import { incidentBlockFixture, incidentSnapshot } from '@/fixtures/design';

vi.mock('react-i18next', () => {
    const t = (key: string, values: Record<string, string> = {}) =>
        key.replace(
            /{{(\w+)}}|:(\w+)/g,
            (_, curly?: string, colon?: string) =>
                values[(curly ?? colon)!] ?? (curly ?? colon)!,
        );
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
vi.mock('@inertiajs/react', () => ({
    Link: ({
        prefetch: _prefetch,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean }) => <a {...props} />,
    usePage: () => ({
        url: '/sites/1/checks/1?incident=1',
        props: {
            timezone: 'UTC',
            errors: {},
            auth: { canManageChannels: true },
        },
    }),
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        put: vi.fn(),
    }),
    useHttp: () => ({
        processing: false,
        get: () => new Promise(() => {}),
        cancel: vi.fn(),
    }),
    router: { on: () => () => {}, post: vi.fn(), delete: vi.fn() },
}));
vi.mock('@/hooks/use-mobile', () => ({
    useIsMobile: () => false,
    useIsBelowSm: () => false,
}));

afterEach(cleanup);

const delivery: Heptapod.Data.Ui.IncidentDeliveryData = {
    address: 'ops@example.test',
    event_type: 'cron.task_result_changed',
    state: 'logged',
    diagnosis: null,
    sent_at: null,
    scheduled_at: '2026-10-21T11:50:00Z',
    diagnosis_params: null,
    event_id: 900,
    id: 901,
    digest: false,
    can_preview: false,
    event_label: 'Nightly backup: Failed',
    timeline_time: '2026-10-21T11:50:00Z',
    sent_delay_seconds: null,
    retry_count: 0,
};

function openFixture() {
    const incident = incidentSnapshot.find(
        (row) => row.check === 'uptime' && row.resolved_at === null,
    );
    if (!incident) throw new Error('Open uptime incident fixture missing');
    return incidentBlockFixture(incident.id, 'populated');
}

function resolvedFixture() {
    const fixture = openFixture();
    return {
        ...fixture,
        block: {
            ...fixture.block,
            incident: {
                ...fixture.block.incident,
                started_at: '2026-10-21T11:00:00Z',
                resolved_at: '2026-10-21T11:26:00Z',
                duration_seconds: 26 * 60,
            },
            evidence: {
                facts: {},
                summary: 'HTTP 503 at opening',
                summary_params: {},
                opened_at: '2026-10-21T11:00:00Z',
                recovered_at: '2026-10-21T11:26:00Z',
                recovery_summary: 'Site is reachable',
                recovery_summary_params: {},
                retained_good_results_since_recovery: 3,
                good_results_capped: false,
            },
            other_deliveries: [delivery],
            other_deliveries_pagination: {
                current_page: 1,
                per_page: 50,
                total: 1,
                last_page: 1,
                next_page_url: null,
                previous_page_url: null,
                page_name: 'incident_notifications_page',
            },
        },
    };
}

function renderBlock(
    fixture: ReturnType<typeof openFixture>,
    {
        isInternal = false,
        archivedAt = null,
    }: { isInternal?: boolean; archivedAt?: string | null } = {},
) {
    render(
        <TooltipProvider>
            <IncidentBlock
                block={fixture.block}
                site={fixture.site}
                client={{
                    ...fixture.client,
                    is_internal: isInternal,
                    archived_at: archivedAt,
                }}
                mailDesign="branded"
                maintenance={null}
                ownRun={null}
                focusOnMount={false}
            />
        </TooltipProvider>,
    );
    return document.querySelector<HTMLElement>('[data-incident-block]')!;
}

it('renders an open incident with its number, live duration and the Now line, without episode evidence', () => {
    const fixture = openFixture();
    const block = renderBlock(fixture);

    expect(within(block).getByRole('heading', { level: 2 }).textContent).toBe(
        `Incident #${fixture.block.incident.id}`,
    );
    // One meta line: " · " only between facts (state + duration · since).
    expect(block.textContent).toMatch(
        /incidents\.state\.open \S+\s·\ssince \S/,
    );
    expect(screen.queryByText('Evidence at close')).toBeNull();
    // The live Now line closes the open timeline.
    expect(block.textContent).toContain('Now · incidents.state.open');
});

it('renders a resolved incident with its close, evidence at close and no live line', () => {
    const block = renderBlock(resolvedFixture());

    expect(block.textContent).toContain('Resolved after 26m');
    expect(block.textContent).not.toContain('incidents.state.open');
    // Episode-scoped evidence only.
    expect(screen.getByText('Evidence at close')).toBeTruthy();
    expect(screen.getByText('HTTP 503 at opening')).toBeTruthy();
    expect(screen.getByText('Site is reachable')).toBeTruthy();
    expect(block.textContent).not.toContain('Now · incidents.state.open');
    // The note is edited in a sheet, never inline.
    expect(screen.queryByRole('textbox', { name: 'Internal note' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Add note' }));
    const sheet = document.querySelector<HTMLElement>('[role="dialog"]')!;
    expect(
        within(sheet).getByRole('textbox', { name: 'Internal note' }),
    ).toBeTruthy();
    // Mail of events outside the timeline, named by its event.
    const other = screen
        .getByText('Other notifications')
        .closest('section') as HTMLElement;
    expect(other.textContent).toContain('Nightly backup: Failed · logged');
});

it('offers Send incident to client for a client site and not for a No client site', () => {
    renderBlock(openFixture());
    expect(
        screen.queryAllByText('client_messages.send_incident_action'),
    ).toHaveLength(1);
    cleanup();

    renderBlock(openFixture(), { isInternal: true });
    expect(
        screen.queryAllByText('client_messages.send_incident_action'),
    ).toEqual([]);
});

it('keeps the incident of an archived client readable without note or reminder snooze', () => {
    const fixture = openFixture();
    renderBlock(
        { ...fixture, block: { ...fixture.block, can_snooze: true } },
        { archivedAt: '2026-10-21T12:00:00Z' },
    );

    expect(screen.getByText('Internal note')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Add note' })).toBeNull();
    expect(screen.queryByText('Snooze reminders')).toBeNull();
});
