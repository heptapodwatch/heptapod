import { router } from '@inertiajs/react';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { CommandPalette } from '@/components/command-palette';
import { navigation } from '@/lib/navigation';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    usePage: () => ({ props: { timezone: 'UTC', locale: 'en' } }),
}));
vi.mock('react-i18next', () => {
    const t = (key: string) => key;
    return { useTranslation: () => ({ t, i18n: { language: 'en', t } }) };
});
HTMLElement.prototype.scrollIntoView = vi.fn();
let visit: ReturnType<typeof vi.spyOn>;
let post: ReturnType<typeof vi.spyOn>;
const onShowShortcuts = vi.fn();

beforeEach(() => {
    visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    post = vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
    vi.stubGlobal(
        'fetch',
        vi.fn(async () =>
            Response.json({
                sites: [],
                clients: [],
                incidents: [],
                servers: [],
            }),
        ),
    );
    window.matchMedia = vi.fn().mockReturnValue({
        matches: false,
        addEventListener: vi.fn(),
    });
    localStorage.clear();
    onShowShortcuts.mockClear();
});
afterEach(() => {
    vi.useRealTimers();
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    document.documentElement.classList.remove('dark');
});

function palette() {
    render(
        <CommandPalette
            open
            onOpenChange={vi.fn()}
            onOpen={vi.fn()}
            onCloseAutoFocus={vi.fn()}
            destinations={navigation}
            onShowShortcuts={onShowShortcuts}
        />,
    );
}

const option = (name: string) => screen.getByRole('option', { name });

it('offers every destination once and navigates to it', () => {
    palette();
    const hrefs = new Set(navigation.map((entry) => entry.href));
    const goTo = screen.getByText('Go to', {
        selector: '[cmdk-group-heading]',
    }).parentElement!;
    expect(goTo.querySelectorAll('[cmdk-item]')).toHaveLength(hrefs.size);
    // System and System health share /system, Settings and Profile their address: one command each, named after the
    // destination as `?` names it; the rail entry's title still finds it.
    expect(option('System healthG H')).toBeTruthy();
    expect(option('Profile')).toBeTruthy();
    expect(screen.queryByRole('option', { name: 'Settings' })).toBeNull();
    fireEvent.change(screen.getByRole('combobox'), {
        target: { value: 'quiet hours' },
    });
    fireEvent.click(option('Alerts'));
    expect(visit).toHaveBeenCalledWith('/settings/alerts');
});

it('switches the device theme, opens the shortcut sheet and logs out from the palette', async () => {
    palette();
    fireEvent.click(option('Theme: Dark'));
    expect(document.documentElement.classList.contains('dark')).toBe(true);
    expect(localStorage.getItem('appearance')).toBe('dark');

    fireEvent.click(screen.getByRole('option', { name: /Keyboard shortcuts/ }));
    expect(onShowShortcuts).toHaveBeenCalledTimes(1);

    fireEvent.click(option('Log out'));
    expect(post).toHaveBeenCalledWith('/logout');
    await act(async () => {});
});

it('shows the server results in the server order, typo matches included, while cmdk ranks the local commands', async () => {
    vi.useFakeTimers();
    const site = (id: number, name: string, url: string) => ({
        id,
        name,
        url,
        client_id: 1,
        state: 'ok',
        icon_url: null,
        icon_backing: 'none',
        client_name: 'Osterberg Haus',
    });
    vi.stubGlobal(
        'fetch',
        vi.fn(async () =>
            Response.json({
                sites: [
                    site(2, 'Website', 'https://osterberghaus.example'),
                    site(1, 'Shop', 'https://shop.osterberghaus.example'),
                ],
                clients: [],
                incidents: [],
                servers: [],
            }),
        ),
    );
    palette();
    fireEvent.change(screen.getByRole('combobox'), {
        target: { value: 'osterbergaus' },
    });
    await act(async () => {
        await vi.advanceTimersByTimeAsync(200);
    });
    vi.useRealTimers();
    const sites = screen.getByText('Sites', {
        selector: '[cmdk-group-heading]',
    }).parentElement!;
    expect(
        [...sites.querySelectorAll('[cmdk-item] .min-w-0 > :first-child')].map(
            (title) => title.textContent,
        ),
    ).toEqual(['Website', 'Shop']);
    expect(screen.queryByRole('option', { name: 'Theme: Dark' })).toBeNull();
});

it('never shows the results of an earlier query while the next one waits', async () => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn(async () =>
            Response.json({
                sites: [
                    {
                        id: 1,
                        name: 'Darkroom',
                        url: 'https://darkroom.example',
                        client_id: 1,
                        state: 'ok',
                        icon_url: null,
                        icon_backing: 'none',
                        client_name: null,
                    },
                ],
                clients: [],
                incidents: [],
                servers: [],
            }),
        ),
    );
    palette();
    const input = screen.getByRole('combobox');
    fireEvent.change(input, { target: { value: 'darkroom' } });
    await act(async () => {
        await vi.advanceTimersByTimeAsync(200);
    });
    expect(screen.queryByText('Darkroom')).not.toBeNull();
    fireEvent.change(input, { target: { value: 'dark' } });
    expect(screen.queryByText('Darkroom')).toBeNull();
    expect(option('Theme: Dark')).not.toBeNull();
    vi.useRealTimers();
});
