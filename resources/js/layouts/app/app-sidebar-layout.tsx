import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppMobileHeader } from '@/components/app-mobile-header';
import { FormActionsDock } from '@/components/form-section';
import { LiveProvider } from '@/components/live-provider';
import { RunningNowShell } from '@/components/running-now-shell';
import { KeyboardShortcutsDialog } from '@/components/keyboard-shortcuts-dialog';
import { CommandPalette } from '@/components/command-palette';
import { StreamLostStrip } from '@/components/stream-lost-strip';
import { useShellLiveReload } from '@/hooks/use-live';
import { useRef, useState, type ComponentProps } from 'react';
import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { visibleNavigation } from '@/lib/navigation';
import { shortcutList, useGlobalShortcuts } from '@/lib/shortcuts';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({ children }: AppLayoutProps) {
    const { props } = usePage();
    const { t } = useTranslation();
    const [searchOpen, setSearchOpen] = useState(false);
    const [shortcutsOpen, setShortcutsOpen] = useState(false);
    // Every destination the user may open; the G shortcuts include the System rail's pages.
    const destinations = visibleNavigation(props.auth);
    const shortcuts = shortcutList(destinations);
    useGlobalShortcuts({
        entries: props.auth.user ? destinations : [],
        onHelp: () => setShortcutsOpen(true),
    });
    const paletteFocus = useRef<HTMLElement | SVGElement | null>(null);
    const rememberPaletteFocus = (element: Element | null) => {
        paletteFocus.current =
            element instanceof HTMLElement || element instanceof SVGElement
                ? element
                : null;
    };
    const openSearch = (trigger: HTMLButtonElement) => {
        rememberPaletteFocus(trigger);
        setSearchOpen(true);
    };
    const restorePaletteFocus: NonNullable<
        ComponentProps<typeof CommandPalette>['onCloseAutoFocus']
    > = (event) => {
        // The drawer search disappears on open; return to the mobile-bar search.
        // Navigation can unmount AppLayout, leaving no shell focus target.
        const opener = paletteFocus.current;
        const openerVisible =
            opener?.isConnected &&
            opener.getClientRects().length > 0 &&
            !opener.closest('[data-mobile="true"][data-state="closed"]');
        const target = openerVisible
            ? opener
            : document.querySelector<HTMLButtonElement>(
                  '[data-command-palette-trigger="mobile"]',
              );
        if (target && target.getClientRects().length > 0) {
            event.preventDefault();
            target.focus();
        }
    };
    return (
        <LiveProvider>
            <ShellHealthLive />
            {props.runningNow !== undefined && <RunningNowShell />}
            <AppShell variant="sidebar">
                {/* The first stop of the keyboard: past the sidebar and a page's rail, straight to the page. */}
                <a
                    href="#main-content"
                    className="sr-only rounded-md bg-background px-3 py-2 text-sm font-medium shadow-md focus-ring focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50"
                >
                    {t('Skip to main content')}
                </a>
                <AppSidebar
                    onOpenSearch={openSearch}
                    onOpenShortcuts={() => setShortcutsOpen(true)}
                />
                <AppContent
                    variant="sidebar"
                    className="min-w-0 overflow-x-clip"
                >
                    {/* The phone bar is the page's banner, outside main. */}
                    <AppMobileHeader onOpenSearch={openSearch} />
                    <main
                        id="main-content"
                        tabIndex={-1}
                        className="flex min-w-0 flex-1 flex-col outline-none"
                    >
                        <StreamLostStrip />
                        <FormActionsDock>{children}</FormActionsDock>
                    </main>
                </AppContent>
                {props.auth.user && (
                    <CommandPalette
                        open={searchOpen}
                        onOpenChange={setSearchOpen}
                        onOpen={rememberPaletteFocus}
                        onCloseAutoFocus={restorePaletteFocus}
                        destinations={destinations}
                        onShowShortcuts={() => setShortcutsOpen(true)}
                    />
                )}
                <KeyboardShortcutsDialog
                    open={shortcutsOpen}
                    onOpenChange={setShortcutsOpen}
                    shortcuts={shortcuts}
                />
            </AppShell>
        </LiveProvider>
    );
}

function ShellHealthLive() {
    useShellLiveReload('overallHealth');
    return null;
}
