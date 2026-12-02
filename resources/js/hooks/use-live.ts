import type { ReloadOptions } from '@inertiajs/core';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import {
    markLiveDataStale,
    onLiveSignal,
    useStreamState,
    type LiveSignal,
} from '@/lib/live-store';
import { replaceEqualDeep } from '@/lib/replace-equal-deep';

export {
    isCoalescedStateChange,
    useRunState,
    useStreamState,
} from '@/lib/live-store';

type LiveReloadOptions = {
    coalesceMs?: number;
    pollFallback?: boolean;
    missingResource?: { url: string; message: string };
};

type ShellProp = 'overallHealth' | 'runningNow';

/**
 * The shell's live props and the signals that change them. A page reload that listens to one of a prop's topics carries
 * that prop for all of its topics, so a signal costs one request; the shell reloads a prop alone only while no mounted
 * page reload carries it.
 */
const shellProps: Record<
    ShellProp,
    { topics: string[]; accepts: (signal: LiveSignal) => boolean }
> = {
    overallHealth: { topics: ['state.changed'], accepts: () => true },
    // Lifecycle only: progress comes from the live run map, and scheduled runs never reload Running now.
    runningNow: {
        topics: [
            'run.queued',
            'run.finished',
            'import.changed',
            'backup.changed',
        ],
        accepts: (signal) => !signal.run || signal.run.origin === 'manual',
    },
};
const carriers = new Map<ShellProp, number>();
const carrierListeners = new Set<() => void>();
const subscribeCarriers = (listener: () => void) => {
    carrierListeners.add(listener);
    return () => {
        carrierListeners.delete(listener);
    };
};
const countCarriers = (props: ShellProp[], delta: 1 | -1) => {
    props.forEach((prop) =>
        carriers.set(prop, (carriers.get(prop) ?? 0) + delta),
    );
    carrierListeners.forEach((listener) => listener());
};

// Shell prop refreshes a reload claimed but never delivered (it stopped first). The prop's next owner, a page reload or
// the shell, takes them, so a claimed refresh is handed on, never dropped.
const owed = new Set<ShellProp>();
const owedListeners = new Set<() => void>();
const handBack = (props: ShellProp[]) => {
    if (props.length === 0) return;
    props.forEach((prop) => owed.add(prop));
    owedListeners.forEach((listener) => listener());
};
const isShellProp = (prop: string): prop is ShellProp =>
    Object.hasOwn(shellProps, prop);

/** Keeps one shell prop (the sidebar's health, Running now) live on pages whose own reload does not carry it. */
export function useShellLiveReload(prop: ShellProp) {
    const pageCarriesProp = useSyncExternalStore(
        subscribeCarriers,
        () => (carriers.get(prop) ?? 0) > 0,
    );
    useLiveReloadFor(
        [],
        shellProps[prop].topics,
        [prop],
        shellProps[prop].accepts,
        !pageCarriesProp,
    );
}

/**
 * Reloads `only` after a signal of `topics` that passes `filter`. The reload also carries every shell prop the page
 * shares whose topics overlap `topics`, for all of that prop's signals: a signal only the shell prop takes reloads it alone.
 */
export function useLiveReload(
    topics: string[],
    only: string[],
    filter?: (signal: LiveSignal) => boolean,
    enabled = true,
    options: LiveReloadOptions = {},
): (options?: ReloadOptions) => void {
    const { props } = usePage();
    const carried = (Object.keys(shellProps) as ShellProp[]).filter(
        (prop) =>
            (props as Record<string, unknown>)[prop] !== undefined &&
            shellProps[prop].topics.some((topic) => topics.includes(topic)),
    );
    return useLiveReloadFor(carried, topics, only, filter, enabled, options);
}

function useLiveReloadFor(
    carried: ShellProp[],
    topics: string[],
    only: string[],
    filter: ((signal: LiveSignal) => boolean) | undefined,
    enabled: boolean,
    {
        coalesceMs = 1_000,
        pollFallback = true,
        missingResource,
    }: LiveReloadOptions = {},
): (options?: ReloadOptions) => void {
    const { url, props } = usePage();
    const carriedKey = carried.join();
    const status = useStreamState('status');
    const reconnected = useStreamState('reconnected');
    const dataReloadFailed = useStreamState('dataReloadFailed');
    const latest = useRef({ topics, only, filter, missingResource, props });
    latest.current = { topics, only, filter, missingResource, props };
    const suspended = useRef(false);
    const missingHandled = useRef(false);
    const cancelReloads = useRef(new Set<() => void>());
    const schedule = useRef<
        (pageProps: boolean, shell: readonly ShellProp[]) => void
    >(() => {});
    const lastReconnect = useRef(reconnected);
    const isCurrentPage = () => {
        const pageUrl = new URL(url, window.location.origin);
        return (
            window.location.pathname === pageUrl.pathname &&
            window.location.search === pageUrl.search
        );
    };

    // Manual partial reloads use the same resource-gone boundary as live reloads.
    const reloadPage = (options: ReloadOptions = {}) => {
        let cancel: (() => void) | undefined;
        router.reload({
            ...options,
            onCancelToken: (token) => {
                cancel = token.cancel;
                cancelReloads.current.add(cancel);
                options.onCancelToken?.(token);
            },
            // Rows and series that did not change keep their objects, so their components skip the update.
            onBeforeUpdate: (page) => {
                const shown = latest.current.props as Record<string, unknown>;
                const fresh = page.props as Record<string, unknown>;
                for (const key of Object.keys(fresh)) {
                    fresh[key] = replaceEqualDeep(shown[key], fresh[key]);
                }
                return options.onBeforeUpdate?.(page);
            },
            onHttpException: (response) => {
                const parent = latest.current.missingResource;
                if (response.status !== 404 || !parent) {
                    return options.onHttpException?.(response);
                }
                if (
                    !missingHandled.current &&
                    !suspended.current &&
                    isCurrentPage()
                ) {
                    missingHandled.current = true;
                    router.visit(parent.url, {
                        replace: true,
                        onSuccess: () =>
                            router.flash('toast', {
                                type: 'success',
                                message: parent.message,
                            }),
                    });
                }
                return false;
            },
            onFinish: (visit) => {
                if (cancel) cancelReloads.current.delete(cancel);
                options.onFinish?.(visit);
            },
        });
    };

    useEffect(() => {
        suspended.current = false;
        missingHandled.current = false;
        let timer: number | undefined;
        let mounted = true;
        let inFlight = false;
        let dirty = false;
        // What the next reload asks for: the page's props, and the carried shell props a signal changed.
        let pageDirty = false;
        const shellDirty = new Set<ShellProp>();
        let inFlightShell: ShellProp[] = [];
        const reload = () => {
            timer = undefined;
            if (!mounted || !isCurrentPage() || missingHandled.current) return;
            if (document.hidden || suspended.current || inFlight) {
                dirty = true;
                return;
            }
            const requested = [
                ...new Set([
                    ...(pageDirty ? latest.current.only : []),
                    ...shellDirty,
                ]),
            ];
            dirty = false;
            pageDirty = false;
            shellDirty.clear();
            // An empty `only` would reload every prop.
            if (requested.length === 0) return;
            inFlight = true;
            inFlightShell = requested.filter(isShellProp);
            reloadPage({
                only: requested,
                onNetworkError: () => {
                    markLiveDataStale();
                    return false;
                },
                onFinish: () => {
                    inFlight = false;
                    inFlightShell = [];
                    if (mounted && dirty) schedule.current(false, []);
                },
            });
        };
        schedule.current = (pageProps, shell) => {
            if (!enabled || !mounted || missingHandled.current) return;
            if (pageProps) pageDirty = true;
            shell.forEach((prop) => shellDirty.add(prop));
            if (document.hidden || suspended.current || inFlight) {
                dirty = true;
                return;
            }
            if (timer === undefined)
                timer = window.setTimeout(reload, coalesceMs);
        };
        const unsubscribe = enabled
            ? onLiveSignal((signal) => {
                  const forPage =
                      latest.current.topics.includes(signal.topic) &&
                      (!latest.current.filter || latest.current.filter(signal));
                  const forShell = carried.filter(
                      (prop) =>
                          shellProps[prop].topics.includes(signal.topic) &&
                          shellProps[prop].accepts(signal),
                  );
                  if (forPage || forShell.length > 0) {
                      schedule.current(forPage, forShell);
                  }
              })
            : () => {};
        if (enabled) countCarriers(carried, 1);
        // The shell props this reload owns: those it carries, or the shell's own.
        const owns = [...carried, ...only.filter(isShellProp)];
        const takeOwed = () => {
            const taken = owns.filter((prop) => owed.delete(prop));
            if (taken.length > 0) schedule.current(false, taken);
        };
        if (enabled) {
            owedListeners.add(takeOwed);
            takeOwed();
        }
        // A foreground visit owns navigation. Its redirect must win over stale reloads.
        const removeStart = router.on('start', ({ detail }) => {
            if (detail.visit.async) return;
            suspended.current = true;
            if (timer !== undefined) dirty = true;
            window.clearTimeout(timer);
            timer = undefined;
            cancelReloads.current.forEach((cancel) => cancel());
        });
        const removeFinish = router.on('finish', ({ detail }) => {
            if (detail.visit.async || !mounted || !isCurrentPage()) return;
            suspended.current = false;
            if (dirty) schedule.current(false, []);
        });
        const onVisible = () => {
            if (!document.hidden) schedule.current(true, carried);
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            const undelivered = [
                ...shellDirty,
                ...(pageDirty ? latest.current.only.filter(isShellProp) : []),
                ...inFlightShell,
            ];
            mounted = false;
            suspended.current = true;
            unsubscribe();
            owedListeners.delete(takeOwed);
            if (enabled) countCarriers(carried, -1);
            handBack([...new Set(undelivered)]);
            window.clearTimeout(timer);
            cancelReloads.current.forEach((cancel) => cancel());
            removeStart();
            removeFinish();
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [enabled, carriedKey, coalesceMs, url]);

    useEffect(() => {
        if (!enabled) return;
        if (reconnected > lastReconnect.current) {
            schedule.current(true, carried);
        }
        lastReconnect.current = reconnected;
        // A page that opts out of the fallback poll still polls the shell props it carries.
        if (!pollFallback && carried.length === 0) return;
        if (status !== 'lost' && status !== 'offline' && !dataReloadFailed)
            return;
        const poll = window.setInterval(() => {
            if (!document.hidden) schedule.current(pollFallback, carried);
        }, 15_000);
        return () => window.clearInterval(poll);
    }, [
        enabled,
        status,
        reconnected,
        dataReloadFailed,
        pollFallback,
        carriedKey,
    ]);

    return reloadPage;
}
