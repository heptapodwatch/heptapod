import {
    partialReloadRequestsProp,
    type ActiveVisit,
    type ReloadOptions,
} from '@inertiajs/core';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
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
type VisitProps = Pick<ActiveVisit, 'only' | 'except'>;

/** The shell's live props and the signals that change them. */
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

/*
 * Shell prop state lives here, outside React, so a page remount cannot claim, requeue or cancel it. A signal marks a prop
 * pending; any visit that started after it and succeeds with the prop delivers it, usually the page's own reload, which
 * adds pending props to its `only`. Only when no visit in flight or due will carry it does the shell reload it itself.
 */
let changes = 0;
const changedAt = new Map<ShellProp, number>();
const deliveredAt = new Map<ShellProp, number>();
const visits = new Map<
    string,
    { visit: VisitProps; startedAt: number; succeeded: boolean }
>();
let pageReloadsDue = 0;
const wakeListeners = new Set<() => void>();
const wake = () => wakeListeners.forEach((listener) => listener());
const isPending = (prop: ShellProp) =>
    (changedAt.get(prop) ?? 0) > (deliveredAt.get(prop) ?? 0);
const carries = (visit: VisitProps, prop: ShellProp) =>
    (visit.only.length === 0 && visit.except.length === 0) ||
    partialReloadRequestsProp(visit, prop);
const isRefreshing = (prop: ShellProp) =>
    [...visits.values()].some(({ visit }) => carries(visit, prop));
const markChanged = (prop: ShellProp) => {
    changedAt.set(prop, ++changes);
    wake();
};
// Installed by the first shell, so modules that import this one need no router at load.
let tracksVisits = false;
const trackVisits = () => {
    if (tracksVisits) return;
    tracksVisits = true;
    router.on('start', ({ detail }) => {
        if (detail.visit.prefetch) return;
        visits.set(detail.visit.id, {
            visit: detail.visit,
            startedAt: changes,
            succeeded: false,
        });
    });
    router.on('success', ({ detail }) => {
        const entry = detail.visitId ? visits.get(detail.visitId) : undefined;
        if (entry) entry.succeeded = true;
    });
    router.on('finish', ({ detail }) => {
        const entry = visits.get(detail.visit.id);
        if (!entry) return;
        visits.delete(detail.visit.id);
        if (entry.succeeded) {
            (Object.keys(shellProps) as ShellProp[])
                .filter((prop) => carries(entry.visit, prop))
                .forEach((prop) =>
                    deliveredAt.set(
                        prop,
                        Math.max(deliveredAt.get(prop) ?? 0, entry.startedAt),
                    ),
                );
        }
        wake();
    });
};

/** Keeps one shell prop (the sidebar's health, Running now) live on every page; see the shell prop state above. */
export function useShellLiveReload(prop: ShellProp) {
    const status = useStreamState('status');
    const reconnected = useStreamState('reconnected');
    const dataReloadFailed = useStreamState('dataReloadFailed');
    const lastReconnect = useRef(reconnected);

    useEffect(() => {
        trackVisits();
        let timer: number | undefined;
        const fallback = () => {
            timer = undefined;
            if (
                !isPending(prop) ||
                document.hidden ||
                pageReloadsDue > 0 ||
                isRefreshing(prop)
            )
                return;
            router.reload({
                only: [prop],
                onNetworkError: () => {
                    markLiveDataStale();
                    return false;
                },
            });
        };
        const arm = () => {
            if (isPending(prop) && timer === undefined)
                timer = window.setTimeout(fallback, 1_000);
        };
        wakeListeners.add(arm);
        const unsubscribe = onLiveSignal((signal) => {
            if (
                shellProps[prop].topics.includes(signal.topic) &&
                shellProps[prop].accepts(signal)
            )
                markChanged(prop);
        });
        document.addEventListener('visibilitychange', arm);
        arm();
        return () => {
            wakeListeners.delete(arm);
            unsubscribe();
            document.removeEventListener('visibilitychange', arm);
            window.clearTimeout(timer);
        };
    }, [prop]);

    useEffect(() => {
        if (reconnected > lastReconnect.current) markChanged(prop);
        lastReconnect.current = reconnected;
        if (status !== 'lost' && status !== 'offline' && !dataReloadFailed)
            return;
        const poll = window.setInterval(() => {
            if (!document.hidden) markChanged(prop);
        }, 15_000);
        return () => window.clearInterval(poll);
    }, [prop, status, reconnected, dataReloadFailed]);
}

/**
 * Reloads `only` after a signal of `topics` that passes `filter`. The reload also carries the shell props the page shares
 * that are pending and not already on their way, so a signal costs one request.
 */
export function useLiveReload(
    topics: string[],
    only: string[],
    filter?: (signal: LiveSignal) => boolean,
    enabled = true,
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
        let pageDirty = false;
        // Whether this page will reload (a timer, or deferred until the tab shows or a request finishes): the shell waits.
        let due = false;
        const updateDue = () => {
            const next =
                mounted && (timer !== undefined || (dirty && pageDirty));
            if (next === due) return;
            due = next;
            pageReloadsDue += due ? 1 : -1;
            wake();
        };
        const reload = () => {
            timer = undefined;
            if (!mounted || !isCurrentPage() || missingHandled.current) {
                updateDue();
                return;
            }
            if (document.hidden || suspended.current || inFlight) {
                dirty = true;
                updateDue();
                return;
            }
            const pageProps = pageDirty;
            dirty = false;
            pageDirty = false;
            updateDue();
            if (!pageProps) return;
            const shown = latest.current.props as Record<string, unknown>;
            const pendingShellProps = (
                Object.keys(shellProps) as ShellProp[]
            ).filter(
                (prop) =>
                    shown[prop] !== undefined &&
                    isPending(prop) &&
                    !isRefreshing(prop),
            );
            inFlight = true;
            reloadPage({
                only: [
                    ...new Set([...latest.current.only, ...pendingShellProps]),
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
            } else if (timer === undefined) {
                timer = window.setTimeout(reload, coalesceMs);
            }
            updateDue();
        };
        const unsubscribe = enabled
            ? onLiveSignal((signal) => {
                  if (
                      latest.current.topics.includes(signal.topic) &&
                      (!latest.current.filter || latest.current.filter(signal))
                  ) {
                      schedule.current();
                  }
              })
            : () => {};
        // A foreground visit owns navigation. Its redirect must win over stale reloads.
        const removeStart = router.on('start', ({ detail }) => {
            if (detail.visit.async) return;
            suspended.current = true;
            if (timer !== undefined) dirty = true;
            window.clearTimeout(timer);
            timer = undefined;
            updateDue();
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
        // A request in flight finishes across a remount: Inertia applies it only while its page is current.
        return () => {
            mounted = false;
            suspended.current = true;
            unsubscribe();
            window.clearTimeout(timer);
            timer = undefined;
            updateDue();
            removeStart();
            removeFinish();
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [enabled, coalesceMs, url]);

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
