import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import ApiTokens from '@/pages/settings/api-tokens';
import Members from '@/pages/settings/members';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    usePage: () => ({
        props: { locale: 'en', timezone: 'UTC' },
    }),
    router: { on: () => () => {} },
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
    vi.unstubAllGlobals();
});

/** Opens the page's create sheet from its header button by keyboard and closes it with Escape. */
async function openAndClose(opener: HTMLElement, firstField: string) {
    opener.focus();
    fireEvent.click(opener);
    const field = await screen.findByLabelText(firstField);
    expect(document.activeElement).toBe(field);
    fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    await vi.waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await vi.waitFor(() => expect(document.activeElement).toBe(opener));
}

it('returns focus to Add token after the token sheet closes', async () => {
    render(
        <ApiTokens
            tokensPage={{
                tokens: [],
                abilities: [],
                client_abilities: [],
                presets: {
                    read: [],
                    write: [],
                    manage: [],
                    'agent-read': [],
                },
                starting_points: {
                    'read-everything': [],
                    'deploy-automation': null,
                    'full-access': [],
                },
                clients: [],
                has_clients: false,
                timezone: 'UTC',
                mcp_url: null,
                connection_days: 60,
            }}
        />,
    );
    await openAndClose(
        screen.getAllByRole('button', { name: /Add token/ })[0]!,
        'Name',
    );
});

it('returns focus to Invite after the invitation sheet closes', async () => {
    render(
        <Members
            roster={{
                members: [],
                invitations: [],
                clients: [],
                has_clients: false,
                invite_roles: ['Member'],
            }}
        />,
    );
    await openAndClose(screen.getByRole('button', { name: 'Invite' }), 'Email');
});
