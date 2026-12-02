import { act, cleanup, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

type Listener = (event: { detail: Record<string, unknown> }) => void;
type Visit = { id: string; only: string[]; except: string[]; async: true };
type Options = {
    only?: string[];
    onFinish?: (visit: Visit) => void;
    onNetworkError?: (error: Error) => boolean;
    onCancelToken?: (token: { cancel: () => void }) => void;
};

// A router that runs visits like Inertia's: `start` when sent, `success` and `finish` when the test answers one.
const inertia = vi.hoisted(() => {
    const listeners = new Map<string, Set<Listener>>();
    const requests: { visit: Visit; options: Options; done: boolean }[] = [];
    const emit = (name: string, detail: Record<string, unknown>) =>
        listeners.get(name)?.forEach((listener) => listener({ detail }));
    return {
        listeners,
        requests,
        emit,
        router: {
            on: (name: string, listener: Listener) => {
                const set = listeners.get(name) ?? new Set<Listener>();
                set.add(listener);
                listeners.set(name, set);
                return () => set.delete(listener);
            },
            reload: (options: Options) => {
                const visit: Visit = {
                    id: String(requests.length + 1),
                    only: options.only ?? [],
                    except: [],
                    async: true,
                };
                requests.push({ visit, options, done: false });
                emit('start', { visit });
            },
        },
    };
});
vi.mock('@inertiajs/react', () => ({
    router: inertia.router,
    usePage: () => ({
        url: '/',
        props: { overallHealth: null, runningNow: null },
    }),
}));

let live: typeof import('./use-live');
let store: typeof import('@/lib/live-store');

// Each test gets fresh module state and router listeners, and its hooks unmount even when an assertion fails.
beforeEach(async () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-10-21T12:00:00Z'));
    inertia.listeners.clear();
    inertia.requests.length = 0;
    vi.resetModules();
    store = await import('@/lib/live-store');
    live = await import('./use-live');
    act(() => {
        store.setStreamStatus('offline');
        store.markLiveDataFresh();
    });
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

const requested = () => inertia.requests.map(({ visit }) => visit.only);
const answer = (succeeded = true) =>
    act(() => {
        const request = inertia.requests.findLast(({ done }) => !done);
        if (!request) throw new Error('No request in flight');
        request.done = true;
        if (succeeded) inertia.emit('success', { visitId: request.visit.id });
        inertia.emit('finish', { visit: request.visit });
        request.options.onFinish?.(request.visit);
    });
const signal = (
    topic: string,
    ids: Record<string, number> = {},
    origin?: 'manual' | 'scheduled',
) =>
    act(() => {
        store.receiveLiveSignal({
            topic,
            ids,
            at: '',
            ...(origin && {
                run: {
                    check_id: 1,
                    phase: 'queued',
                    queue_position: null,
                    progress_n: null,
                    progress_total: null,
                    started_at: null,
                    actor: null,
                    origin,
                    attempt_id: 1,
                },
            }),
        });
    });
const wait = (ms: number) =>
    act(() => {
        vi.advanceTimersByTime(ms);
    });

it('reloads after the first subscription only when a change since render is reported, and after every reconnect', () => {
    act(() => {
        store.setStreamStatus('connecting');
    });
    renderHook(() => live.useLiveReload(['state.changed'], ['sites']));
    act(() => {
        expect(store.setStreamStatus('connected')).toBe(true);
    });
    wait(1_000);
    expect(requested()).toEqual([]);
    act(() => store.requestCatchUp());
    wait(1_000);
    expect(requested()).toHaveLength(1);
    answer();
    act(() => {
        store.setStreamStatus('lost');
        expect(store.setStreamStatus('connected')).toBe(false);
    });
    wait(1_000);
    expect(requested()).toHaveLength(2);
});

it('shows stale data after a partial reload fails and retries on the next poll', () => {
    act(() => {
        store.setStreamStatus('connected');
        store.markLiveDataFresh();
    });
    const failed = renderHook(() => store.useStreamState('dataReloadFailed'));
    renderHook(() => live.useLiveReload(['state.changed'], ['sites']));
    signal('state.changed');
    wait(1_000);
    expect(requested()).toHaveLength(1);
    act(() => {
        expect(
            inertia.requests[0]?.options.onNetworkError?.(
                new Error('Network error'),
            ),
        ).toBe(false);
    });
    answer(false);
    expect(failed.result.current).toBe(true);
    wait(16_000);
    expect(requested()).toHaveLength(2);
    act(() => store.markLiveDataFresh());
    answer();
    expect(failed.result.current).toBe(false);
});

it('starts a reload during a continuous stream of changes', () => {
    renderHook(() => live.useLiveReload(['state.changed'], ['sites']));

    for (let index = 0; index < 5; index++) {
        signal('state.changed');
        wait(200);
    }
    expect(requested()).toHaveLength(1);
});

it('reloads the shell health with the page in one request per signal, and alone where no page reload takes the signal', () => {
    renderHook(() => live.useShellLiveReload('overallHealth'));
    const page = renderHook(() =>
        live.useLiveReload(
            ['state.changed'],
            ['client'],
            (signal) => signal.ids.client === 7,
        ),
    );

    signal('state.changed', { client: 7 });
    wait(1_000);
    answer();
    signal('state.changed', { client: 8 });
    wait(1_000);
    answer();
    page.unmount();
    signal('state.changed', { client: 7 });
    wait(1_000);
    answer();
    wait(5_000);

    expect(requested()).toEqual([
        ['client', 'overallHealth'],
        ['overallHealth'],
        ['overallHealth'],
    ]);
});

it('reloads Running now with the run board in one request, and alone for a signal only Running now takes', () => {
    renderHook(() => live.useShellLiveReload('runningNow'));
    renderHook(() =>
        live.useLiveReload(
            ['run.queued', 'run.started', 'run.finished'],
            ['current'],
            undefined,
            true,
            { coalesceMs: 2_000, pollFallback: false },
        ),
    );

    for (const [topic, origin] of [
        ['run.queued', 'manual'],
        ['run.started', 'manual'],
        ['run.queued', 'scheduled'],
    ] as const) {
        signal(topic, {}, origin);
        wait(2_000);
        answer();
    }
    signal('backup.changed');
    wait(2_000);
    answer();
    wait(5_000);

    expect(requested()).toEqual([
        ['current', 'runningNow'],
        ['current'],
        ['current'],
        ['runningNow'],
    ]);
});

it('polls the shell health while the stream is lost on a page that opts out of polling, without its own props', () => {
    act(() => {
        store.setStreamStatus('lost');
    });
    renderHook(() => live.useShellLiveReload('overallHealth'));
    renderHook(() =>
        live.useLiveReload(['state.changed'], ['head'], undefined, true, {
            pollFallback: false,
        }),
    );

    wait(16_000);

    expect(requested()).toEqual([['overallHealth']]);
});

it('reloads Running now from the shell when the page that would have carried it stops listening mid-flight', () => {
    renderHook(() => live.useShellLiveReload('runningNow'));
    const importPage = renderHook(
        ({ active }) =>
            live.useLiveReload(
                ['import.progress', 'import.changed'],
                ['importRun'],
                undefined,
                active,
            ),
        { initialProps: { active: true } },
    );

    signal('import.progress');
    wait(1_000);
    // While that reload is in flight the import finishes; its response ends the run and turns the page's listener off.
    signal('import.changed');
    importPage.rerender({ active: false });
    answer();
    wait(1_000);
    answer();
    wait(5_000);

    expect(requested()).toEqual([['importRun'], ['runningNow']]);
});

it('lets the page reload that carries the shell health finish across remounts, with no request of its own', () => {
    renderHook(() => live.useShellLiveReload('overallHealth'));
    const mountPage = () =>
        renderHook(() => live.useLiveReload(['state.changed'], ['sites']));
    const first = mountPage();

    signal('state.changed');
    wait(1_000);
    first.unmount();
    mountPage().unmount();
    mountPage();
    wait(3_000);
    answer();
    wait(5_000);

    expect(requested()).toEqual([['sites', 'overallHealth']]);
});

it('keeps a change that arrives while a reload carrying the prop is in flight pending for the next reload', () => {
    renderHook(() => live.useShellLiveReload('overallHealth'));
    renderHook(() => live.useLiveReload(['state.changed'], ['sites']));

    signal('state.changed');
    wait(1_000);
    signal('state.changed');
    answer();
    wait(1_000);
    answer();
    wait(5_000);

    expect(requested()).toEqual([
        ['sites', 'overallHealth'],
        ['sites', 'overallHealth'],
    ]);
});
