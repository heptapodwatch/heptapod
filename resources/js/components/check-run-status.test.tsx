import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { receiveLiveSignal } from '@/lib/live-store';
import { RunCheckReason, useCheckRun } from './check-run-status';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: { timezone: 'UTC', auth: { user: { id: 7 } }, runningNow: null },
    }),
}));
afterEach(cleanup);

const persisted: Heptapod.Data.Ui.CheckRunStateData = {
    check_id: 273,
    phase: 'running',
    attempt_id: 41,
    queue: 'checks-crawl',
    queue_position: null,
    progress_n: 0,
    progress_total: 1000,
    phase_label: 'sitemap',
    started_at: '2026-12-03T12:00:00Z',
    actor: 'Test',
    due_at: null,
    can_cancel: true,
    requested_at: '2026-12-03T11:59:58Z',
    actor_id: 7,
    origin: 'manual',
};

function CheckPageRunNote() {
    const run = useCheckRun(273, persisted);
    return run ? <RunCheckReason run={run} /> : null;
}

it('moves the check page run note with each received progress signal', () => {
    render(<CheckPageRunNote />);
    expect(screen.getByRole('status').textContent).toContain('0 of 1,000 URLs');

    act(() =>
        receiveLiveSignal({
            topic: 'run.progress',
            ids: { site: 32, check: 273 },
            at: '2026-12-03T12:00:30.000000+00:00',
            run: {
                check_id: 273,
                phase: 'progress',
                queue_position: null,
                progress_n: 300,
                progress_total: 1000,
                started_at: '2026-12-03T12:00:00+00:00',
                actor: 'Test',
                origin: 'manual',
                phase_label: 'sitemap',
                attempt_id: 41,
            },
        }),
    );

    expect(screen.getByRole('status').textContent).toContain(
        '300 of 1,000 URLs',
    );
});
