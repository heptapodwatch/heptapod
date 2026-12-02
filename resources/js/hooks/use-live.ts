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

// Mounted page reloads that take state changes. Each carries the shell's `overallHealth`, so a signal costs one request.
let healthCarriers = 0;
const healthCarrierListeners = new Set<() => void>();
const subscribeHealthCarriers = (listener: () => void) => {
    healthCarrierListeners.add(listener);
    return () => {
        healthCarrierListeners.delete(listener);
    };
};
const countHealthCarrier = (delta: 1 | -1) => {
    healthCarriers += delta;
    healthCarrierListeners.forEach((listener) => listener());
};

/**
 * Keeps the shell's health (the mark's Down count, the sidebar badges) live on pages whose own reload does not carry
 * it. It reloads only the shared `overallHealth` prop, so page lists keep their own buffering.
 */
export function useShellHealthLive() {
    const pageCarriesHealth = useSyncExternalStore(
        subscribeHealthCarriers,
        () => healthCarriers > 0,
    );
    useLiveReloadFor(
        false,
        ['state.changed'],
        ['overallHealth'],
        undefined,
        !pageCarriesHealth,
    );
}

/**
 * Reloads `only` after a signal of `topics` that passes `filter`. A reload that takes state changes also carries the
 * shell's `overallHealth`, for every state change: one that fails `filter` reloads `overallHealth` alone.
 */
export function useLiveReload(
    topics: string[],
    only: string[],
    filter?: (signal: LiveSignal) => boolean,
    enabled = true,
    options: LiveReloadOptions = {},
): (options?: ReloadOptions) => void {
    return useLiveReloadFor(
        topics.includes('state.changed'),
        topics,
        only,
        filter,
        enabled,
        options,
    );
}

function useLiveReloadFor(
    carriesHealth: boolean,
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
    const status = useStreamState('status');
    const reconnected = useStreamState('reconnected');
    const dataReloadFailed = useStreamState('dataReloadFailed');
    const latest = useRef({ topics, only, filter, missingResource, props });
    latest.current = { topics, only, filter, missingResource, props };
    const suspended = useRef(false);
    const missingHandled = useRef(false);
    const cancelReloads = useRef(new Set<() => void>());
    const schedule = useRef<(pageProps?: boolean) => void>(() => {});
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
        // Whether a signal for the page itself arrived since the last reload; otherwise a carrier reloads only its health.
        let pageDirty = false;
        const reload = () => {
            timer = undefined;
            if (!mounted || !isCurrentPage() || missingHandled.current) return;
            if (document.hidden || suspended.current || inFlight) {
                dirty = true;
                return;
            }
            dirty = false;
            inFlight = true;
            const pageProps = !carriesHealth || pageDirty;
            pageDirty = false;
            reloadPage({
                only: [
                    ...(pageProps ? latest.current.only : []),
                    ...(carriesHealth ? ['overallHealth'] : []),
                ],
                onNetworkError: () => {
                    markLiveDataStale();
                    return false;
                },
                onFinish: () => {
                    inFlight = false;
                    if (mounted && dirty) schedule.current(false);
                },
            });
        };
        schedule.current = (pageProps = true) => {
            if (!enabled || !mounted || missingHandled.current) return;
            if (pageProps) pageDirty = true;
            if (document.hidden || suspended.current || inFlight) {
                dirty = true;
                return;
            }
            if (timer === undefined)
                timer = window.setTimeout(reload, coalesceMs);
        };
        const unsubscribe = enabled
            ? onLiveSignal((signal) => {
                  if (!latest.current.topics.includes(signal.topic)) return;
                  const forPage =
                      !latest.current.filter || latest.current.filter(signal);
                  if (
                      forPage ||
                      (carriesHealth && signal.topic === 'state.changed')
                  ) {
                      schedule.current(forPage);
                  }
              })
            : () => {};
        if (enabled && carriesHealth) countHealthCarrier(1);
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
            if (dirty) schedule.current(false);
        });
        const onVisible = () => {
            if (!document.hidden) schedule.current();
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            mounted = false;
            suspended.current = true;
            unsubscribe();
            if (enabled && carriesHealth) countHealthCarrier(-1);
            window.clearTimeout(timer);
            cancelReloads.current.forEach((cancel) => cancel());
            removeStart();
            removeFinish();
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [enabled, carriesHealth, coalesceMs, url]);

    useEffect(() => {
        if (!enabled) return;
        if (reconnected > lastReconnect.current) {
            schedule.current();
        }
        lastReconnect.current = reconnected;
        if (!pollFallback) return;
        if (status !== 'lost' && status !== 'offline' && !dataReloadFailed)
            return;
        const poll = window.setInterval(() => {
            if (!document.hidden) schedule.current();
        }, 15_000);
        return () => window.clearInterval(poll);
    }, [enabled, status, reconnected, dataReloadFailed, pollFallback]);

    return reloadPage;
}
