import { router } from '@inertiajs/react';
import { http, HttpResponseError } from '@inertiajs/core';
import type { ActiveVisit } from '@inertiajs/core';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import AiApps from '@/pages/settings/ai-apps';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    usePage: () => ({
        props: {
            timezone: 'UTC',
            locale: 'en',
            auth: { canManageInstance: true },
        },
    }),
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

const connections: Heptapod.Data.Ui.AiAppsPageData['connections'] = [
    {
        id: 7,
        person: 'Mia Keller',
        email: 'mia@example.test',
        app: 'Claude',
        abilities: ['identity:read'],
        clients: null,
        connected_at: '2026-10-20T12:00:00+00:00',
        last_used_at: null,
    },
];

const page = (enabled: boolean) => (
    <TooltipProvider>
        <AiApps
            enabled={enabled}
            mcp_url={enabled ? 'https://monitor.example.test/api/mcp' : null}
            everyone
            connections={connections}
            connections_pagination={{
                current_page: 1,
                per_page: 50,
                total: connections.length,
                last_page: 1,
                next_page_url: null,
                previous_page_url: null,
                page_name: 'page',
            }}
            unused_days={60}
        />
    </TooltipProvider>
);

it('marks connections as stopped by the saved switch only, and keeps the dialog open when ending one fails', async () => {
    const reload = vi
        .spyOn(router, 'reload')
        .mockImplementation((options) =>
            options?.onFinish?.({} as ActiveVisit),
        );
    vi.spyOn(http.getClient(), 'request').mockRejectedValue(
        new HttpResponseError(
            'gone',
            { status: 404, data: '', headers: {} },
            '/settings/ai-apps/7',
        ),
    );
    const { rerender } = render(page(true));
    fireEvent.click(
        screen.getByRole('checkbox', { name: 'ai_apps.allow.label' }),
    );
    expect(screen.queryByText('ai_apps.connections.stopped')).toBeNull();
    rerender(page(false));
    screen.getByText('ai_apps.connections.stopped');

    fireEvent.click(
        screen.getByRole('button', { name: 'ai_apps.connections.end' }),
    );
    await act(async () => {
        fireEvent.click(
            screen.getByRole('button', {
                name: 'ai_apps.connections.end_confirm',
            }),
        );
    });
    expect(screen.getByRole('dialog').textContent).toContain(
        'errors.404.action',
    );
    expect(reload).toHaveBeenCalledOnce();
});
