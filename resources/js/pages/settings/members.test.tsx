import { http, HttpResponseError } from '@inertiajs/core';
import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { clients } from '@/fixtures/design';
import Members from '@/pages/settings/members';
import { stubPickerFetch } from '@/test/picker-fetch';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
    usePage: () => ({ props: { csrfToken: 'token', timezone: 'UTC' } }),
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
    Element.prototype.scrollIntoView = vi.fn();
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

it('explains why the last active Owner cannot be edited and offers only Close', async () => {
    render(
        <Members
            roster={{
                clients: [],
                invitations: [],
                has_clients: false,
                invite_roles: ['Member'],
                members: [
                    {
                        id: 1,
                        name: 'Last Owner',
                        email: 'owner@example.test',
                        role: 'Owner',
                        client_ids: [],
                        client_scope: 'all',
                        effective_client_scope: 'all',
                        last_active_at: null,
                        disabled: false,
                        is_last_owner: true,
                        can_edit: true,
                        can_deactivate: false,
                        can_reinvite: false,
                        allowed_roles: ['Owner'],
                    },
                ],
            }}
        />,
    );
    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));

    const sheet = await screen.findByRole('dialog', { name: 'Last Owner' });
    const controls = within(sheet);
    expect(controls.getByRole('status').textContent).toBe(
        'The last active Owner cannot be demoted or removed.',
    );
    expect(
        controls
            .getAllByRole('button')
            .map((button) => button.textContent?.trim()),
    ).toEqual(['Close', 'Close']);
    fireEvent.click(controls.getAllByRole('button', { name: 'Close' })[0]!);
    await vi.waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

it('lets the server validate the invite email and shows its error at the field', async () => {
    const originalClient = http.getClient();
    const message = 'The Email field must be a valid email address.';
    http.setClient({
        request: async ({ url, method }) => {
            expect(url).toBe('/settings/members/invitations');
            expect(method).toBe('post');
            throw new HttpResponseError(
                'refused',
                {
                    status: 422,
                    headers: {},
                    data: JSON.stringify({ errors: { email: [message] } }),
                },
                url,
            );
        },
    });
    try {
        render(
            <Members
                roster={{
                    clients: [],
                    invitations: [],
                    members: [],
                    has_clients: false,
                    invite_roles: ['Admin'],
                }}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Invite' }));
        const sheet = within(
            await screen.findByRole('dialog', { name: 'Invite teammate' }),
        );
        const email = sheet.getByRole('textbox', { name: 'Email' });
        fireEvent.change(email, { target: { value: 'not-an-address' } });
        fireEvent.click(sheet.getByRole('button', { name: 'Invite teammate' }));
        expect((await sheet.findByRole('alert')).textContent).toBe(message);
        expect(email.getAttribute('aria-invalid')).toBe('true');
    } finally {
        http.setClient(originalClient);
    }
});

it('names a client picked for a first assignment and marks only a gone one unavailable', async () => {
    const [acme, northwind] = clients;
    stubPickerFetch({ clients: [acme!, northwind!] });
    render(
        <Members
            roster={{
                // The roster ships only assigned clients: Acme is assigned, Northwind is not yet.
                clients: [{ ...acme!, archived: false }],
                invitations: [],
                has_clients: true,
                invite_roles: ['Member'],
                members: [
                    {
                        id: 2,
                        name: 'Mia Member',
                        email: 'mia@example.test',
                        role: 'Member',
                        client_ids: [acme!.id, 99],
                        client_scope: 'restricted',
                        effective_client_scope: 'restricted',
                        last_active_at: null,
                        disabled: false,
                        is_last_owner: false,
                        can_edit: true,
                        can_deactivate: true,
                        can_reinvite: false,
                        allowed_roles: ['Member'],
                    },
                ],
            }}
        />,
    );
    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
    const sheet = within(
        await screen.findByRole('dialog', { name: 'Mia Member' }),
    );
    const chips = () =>
        sheet
            .getByRole('list', { name: 'combobox.selected' })
            .querySelectorAll('[role="listitem"]');
    await vi.waitFor(() =>
        expect([...chips()].map((chip) => chip.textContent)).toEqual([
            'Acme',
            'Unavailable client #:id',
        ]),
    );

    fireEvent.click(sheet.getByRole('combobox', { name: 'Clients' }));
    fireEvent.click(await screen.findByRole('option', { name: 'Northwind' }));
    await vi.waitFor(() =>
        expect([...chips()].map((chip) => chip.textContent)).toEqual([
            'Acme',
            'Unavailable client #:id',
            'Northwind',
        ]),
    );
});
