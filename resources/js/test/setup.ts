import { http, xhrHttpClient } from '@inertiajs/core';
import type { RenderOptions } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, vi } from 'vitest';

// Freeze module initialization as well as each test; hooks may opt into fake timers.
vi.useFakeTimers({ toFake: ['Date'] });
beforeEach(() => vi.useFakeTimers({ toFake: ['Date'] }));
afterEach(() => {
    vi.useRealTimers();
    // A test's stubServer answers only that test.
    http.setClient(xhrHttpClient);
});

// The app loads one catalog per locale and page catalogs with their pages; tests render components without their pages,
// so they get every page catalog, and switch languages directly with i18n.changeLanguage().
const { i18nReady, loadLocale } = await import('@/lib/i18n');
await i18nReady;
const { default: pageCatalogs } =
    await import('../../../scripts/page-catalogs.json');
for (const area of Object.keys(pageCatalogs))
    await import(/* @vite-ignore */ `virtual:page-catalog/${area}`);
await loadLocale('de');

// The app root owns the one TooltipProvider (resources/js/app.tsx) and the app shell the one FormActionsDock;
// every rendered component gets the same ones here.
vi.mock('@testing-library/react', async (importOriginal) => {
    const library =
        await importOriginal<typeof import('@testing-library/react')>();
    const { createElement } = await import('react');
    const { TooltipProvider } = await import('@/components/ui/tooltip');
    const { FormActionsDock } = await import('@/components/form-section');
    const render = ((ui: ReactNode, options?: RenderOptions) => {
        const Wrapper = options?.wrapper;
        return library.render(ui, {
            ...options,
            wrapper: ({ children }: { children: ReactNode }) =>
                createElement(
                    TooltipProvider,
                    null,
                    createElement(
                        FormActionsDock,
                        null,
                        Wrapper
                            ? createElement(Wrapper, null, children)
                            : children,
                    ),
                ),
        });
    }) as typeof library.render;
    return { ...library, render };
});

// The app's root layout provides the timezone (layouts/page-layouts.test.ts proves every page has it); components under
// test read it from the page their test mocks.
vi.mock('@/hooks/use-viewer-timezone', async () => {
    const inertia = await import('@inertiajs/react');
    const { calendarDay } = await import('@/lib/date-time');
    const timezone = () => inertia.usePage().props.timezone;
    return {
        ViewerTimezoneProvider: ({ children }: { children: ReactNode }) =>
            children,
        useViewerTimezone: timezone,
        useViewerToday: () => calendarDay(new Date().toISOString(), timezone()),
    };
});
