import { cleanup, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import { incidentPageFixture, incidentSnapshot } from '@/fixtures/design';
import IncidentDetail from '@/pages/incidents/show';

vi.mock('react-i18next', () => {
    const t = (key: string, values: Record<string, string> = {}) =>
        key.replace(/{{(\w+)}}/g, (_, name: string) => values[name] ?? name);
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({
        prefetch: _prefetch,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean }) => <a {...props} />,
    usePage: () => ({
        url: '/incidents/1',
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
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));
vi.mock('@/hooks/use-live', () => ({
    useLiveReload: vi.fn(),
    isCoalescedStateChange: () => false,
}));
vi.mock('@/hooks/use-requested-run', () => ({
    useRequestedRun: () => ({
        state: { phase: 'idle' },
        finished: null,
        request: vi.fn(),
        accept: vi.fn(),
        abandon: vi.fn(),
        consume: vi.fn(),
    }),
}));

afterEach(cleanup);

function renderIncident(isInternal: boolean) {
    const incident = incidentSnapshot.find(
        (row) => row.check === 'uptime' && row.resolved_at === null,
    );
    if (!incident) throw new Error('Open uptime incident fixture missing');
    const page = incidentPageFixture(incident.id, 'populated');
    render(
        <TooltipProvider>
            <IncidentDetail
                {...page}
                client={{ ...page.client, is_internal: isInternal }}
            />
        </TooltipProvider>,
    );
}

it('offers Send to client for a client site and not for a No client site', () => {
    renderIncident(false);
    expect(
        screen.queryAllByText('client_messages.send_action').length,
    ).toBeGreaterThan(0);
    cleanup();

    renderIncident(true);
    expect(screen.queryAllByText('client_messages.send_action')).toEqual([]);
});
