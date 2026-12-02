import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import {
    markLiveDataFresh,
    receiveLiveSignal,
    setStreamStatus,
    useStreamState,
} from '@/lib/live-store';
import { useLiveReload, useShellLiveReload } from './use-live';

const { reload } = vi.hoisted(() => ({ reload: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    router: { reload, on: () => () => {} },
    usePage: () => ({
        url: '/',
        props: { overallHealth: null, runningNow: null },
    }),
}));

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-10-21T12:00:00Z'));
    act(() => {
        setStreamStatus('offline');
        markLiveDataFresh();
    });
});

afterEach(() => {
    vi.useRealTimers();
    reload.mockReset();
});

// A reload still in flight at unmount is handed on to the next owner of its shell props: finish it first.
const reloadedProps = () => reload.mock.calls.map(([options]) => options.only);
const finishLastReload = () =>
    act(() => {
        reload.mock.calls.at(-1)?.[0].onFinish();
    });

it('reloads after the first subscription only when a change since render is reported, and after every reconnect', async () => {
    // A fresh store: the tab's first connection is the case under test.
    vi.resetModules();
    const store = await import('@/lib/live-store');
    const { useLiveReload: freshReload } = await import('./use-live');
    const { unmount } = renderHook(() =>
        freshReload(['state.changed'], ['sites']),
    );
    const settle = () =>
        act(() => {
            vi.advanceTimersByTime(1_000);
        });

    act(() => {
        store.setStreamStatus('connecting');
    });
    act(() => {
        expect(store.setStreamStatus('connected')).toBe(true);
    });
    settle();
    expect(reload).not.toHaveBeenCalled();
    act(() => store.requestCatchUp());
    settle();
    expect(reload).toHaveBeenCalledTimes(1);
    act(() => {
        reload.mock.calls[0]?.[0].onFinish();
    });
    act(() => {
        store.setStreamStatus('lost');
        expect(store.setStreamStatus('connected')).toBe(false);
    });
    settle();
    expect(reload).toHaveBeenCalledTimes(2);
    finishLastReload();
    unmount();
});

it('shows stale data after a partial reload fails and retries on the next poll', () => {
    act(() => {
        setStreamStatus('connected');
        markLiveDataFresh();
    });
    const { result, unmount: unmountState } = renderHook(() =>
        useStreamState('dataReloadFailed'),
    );
    const { unmount } = renderHook(() =>
        useLiveReload(['state.changed'], ['sites']),
    );
    act(() => {
        receiveLiveSignal({ topic: 'state.changed', ids: {}, at: '' });
        vi.advanceTimersByTime(1_000);
    });
    expect(reload).toHaveBeenCalledTimes(1);
    act(() => {
        expect(
            reload.mock.calls[0]?.[0].onNetworkError(
                new Error('Network error'),
            ),
        ).toBe(false);
        reload.mock.calls[0]?.[0].onFinish();
    });
    expect(result.current).toBe(true);
    act(() => {
        vi.advanceTimersByTime(16_000);
    });
    expect(reload).toHaveBeenCalledTimes(2);
    act(() => {
        markLiveDataFresh();
        reload.mock.calls[1]?.[0].onFinish();
    });
    expect(result.current).toBe(false);
    finishLastReload();
    unmount();
    unmountState();
});

it('starts a reload during a continuous stream of changes', () => {
    const { unmount } = renderHook(() =>
        useLiveReload(['state.changed'], ['sites']),
    );

    for (let index = 0; index < 5; index++) {
        act(() => {
            receiveLiveSignal({ topic: 'state.changed', ids: {}, at: '' });
            vi.advanceTimersByTime(200);
        });
    }
    expect(reload).toHaveBeenCalledTimes(1);
    finishLastReload();
    unmount();
});

it('reloads the shell health with the page in one request per signal, and alone where no page reload takes the signal', () => {
    const reloadedProps = () =>
        reload.mock.calls.map(([options]) => options.only);
    const signal = (client: number) =>
        act(() => {
            receiveLiveSignal({
                topic: 'state.changed',
                ids: { client },
                at: '',
            });
            vi.advanceTimersByTime(1_000);
        });
    const finish = () =>
        act(() => {
            reload.mock.calls.at(-1)?.[0].onFinish();
        });
    const shell = renderHook(() => useShellLiveReload('overallHealth'));
    const page = renderHook(() =>
        useLiveReload(
            ['state.changed'],
            ['client'],
            (signal) => signal.ids.client === 7,
        ),
    );

    signal(7);
    finish();
    signal(8);
    finish();
    expect(reloadedProps()).toEqual([
        ['client', 'overallHealth'],
        ['overallHealth'],
    ]);

    finishLastReload();
    page.unmount();
    signal(7);
    expect(reloadedProps().at(-1)).toEqual(['overallHealth']);
    expect(reload).toHaveBeenCalledTimes(3);
    finishLastReload();
    shell.unmount();
});

it('reloads Running now with the run board in one request, and alone for a signal only Running now takes', () => {
    const run = (topic: string, origin: 'manual' | 'scheduled') =>
        act(() => {
            receiveLiveSignal({
                topic,
                ids: {},
                at: '',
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
            });
            vi.advanceTimersByTime(2_000);
        });
    const shell = renderHook(() => useShellLiveReload('runningNow'));
    const board = renderHook(() =>
        useLiveReload(
            ['run.queued', 'run.started', 'run.finished'],
            ['current'],
            undefined,
            true,
            { coalesceMs: 2_000, pollFallback: false },
        ),
    );

    run('run.queued', 'manual');
    finishLastReload();
    run('run.started', 'manual');
    finishLastReload();
    run('run.queued', 'scheduled');
    finishLastReload();
    act(() => {
        receiveLiveSignal({ topic: 'backup.changed', ids: {}, at: '' });
        vi.advanceTimersByTime(2_000);
    });
    expect(reloadedProps()).toEqual([
        ['current', 'runningNow'],
        ['current'],
        ['current'],
        ['runningNow'],
    ]);
    finishLastReload();
    board.unmount();
    shell.unmount();
});

it('polls only the carried shell props while the stream is lost on a page that opts out of polling', () => {
    act(() => {
        setStreamStatus('lost');
    });
    const shell = renderHook(() => useShellLiveReload('overallHealth'));
    const activity = renderHook(() =>
        useLiveReload(['state.changed'], ['head'], undefined, true, {
            pollFallback: false,
        }),
    );

    act(() => {
        vi.advanceTimersByTime(16_000);
    });
    expect(reloadedProps()).toEqual([['overallHealth']]);
    finishLastReload();
    activity.unmount();
    shell.unmount();
});

it('hands a Running now refresh the page claimed but did not deliver back to the shell when the page stops carrying it', () => {
    const importSignal = (topic: string) =>
        act(() => {
            receiveLiveSignal({ topic, ids: {}, at: '' });
        });
    const shell = renderHook(() => useShellLiveReload('runningNow'));
    const importPage = renderHook(
        ({ active }) =>
            useLiveReload(
                ['import.progress', 'import.changed'],
                ['importRun'],
                undefined,
                active,
            ),
        { initialProps: { active: true } },
    );

    importSignal('import.progress');
    act(() => {
        vi.advanceTimersByTime(1_000);
    });
    // While that reload is in flight the import finishes: Running now changes, and the response ends the run.
    importSignal('import.changed');
    importPage.rerender({ active: false });
    act(() => {
        vi.advanceTimersByTime(1_000);
    });

    expect(reloadedProps()).toEqual([['importRun'], ['runningNow']]);
    finishLastReload();
    importPage.unmount();
    shell.unmount();
});
