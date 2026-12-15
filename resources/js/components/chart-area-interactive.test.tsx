import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ChartAreaInteractive } from './chart-area-interactive';

const reload = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({
    router: { reload },
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));

const series = (
    key: Heptapod.Enums.ResponseTimeRange,
): Heptapod.Data.Ui.ResponseTimeSeriesData => ({
    key,
    points: [],
    recent_average_ms: null,
    deploys: [],
});

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe() {}
            unobserve() {}
            disconnect() {}
        },
    );
});
afterEach(() => {
    cleanup();
    reload.mockClear();
    vi.unstubAllGlobals();
});

const view = (name: string) => screen.getByRole('radio', { name });
const phaseCaption = () => screen.getByText('5-minute maximum per phase');

it('shows the phases at 24 hours and returns to the total when a longer range is chosen', () => {
    render(<ChartAreaInteractive series={series('24h')} phases={[]} />);
    fireEvent.click(view('Phases'));
    expect(view('Phases').getAttribute('aria-checked')).toBe('true');
    expect(phaseCaption().getAttribute('aria-hidden')).toBeNull();

    fireEvent.click(
        within(
            screen.getByRole('radiogroup', { name: 'Time range' }),
        ).getByRole('radio', { name: '7 days' }),
    );
    expect(reload).toHaveBeenCalledWith(
        expect.objectContaining({ data: { response_range: '7d' } }),
    );
    expect(view('Total').getAttribute('aria-checked')).toBe('true');
    expect(phaseCaption().getAttribute('aria-hidden')).toBe('true');
});

it('keeps Phases unavailable past 24 hours and says why', async () => {
    render(<ChartAreaInteractive series={series('7d')} phases={[]} />);
    const phases = view('Phases');
    expect(phases.getAttribute('aria-disabled')).toBe('true');
    // The reason is its description before any tooltip opens.
    expect(
        document.getElementById(phases.getAttribute('aria-describedby') ?? '')
            ?.textContent,
    ).toBe('Phases are kept for 24 hours.');
    fireEvent.click(phases);
    expect(phases.getAttribute('aria-checked')).toBe('false');
    expect(view('Total').getAttribute('aria-checked')).toBe('true');
    expect(
        (await screen.findAllByText('Phases are kept for 24 hours.')).length,
    ).toBeGreaterThan(0);
});

it('keeps Total when the reload to 24 hours fails and the range stays at 7 days', () => {
    render(
        <ChartAreaInteractive
            series={{ ...series('7d'), recent_average_ms: 240 }}
            phases={[]}
        />,
    );
    fireEvent.click(
        within(
            screen.getByRole('radiogroup', { name: 'Time range' }),
        ).getByRole('radio', { name: '24 hours' }),
    );
    const request = reload.mock.calls[0]![0] as {
        onStart: () => void;
        onFinish: () => void;
    };
    act(() => request.onStart());
    fireEvent.click(view('Phases'));
    // A failed reload finishes without new props: the loaded range is still 7 days.
    act(() => request.onFinish());
    expect(view('Total').getAttribute('aria-checked')).toBe('true');
    expect(view('Phases').getAttribute('aria-disabled')).toBe('true');
    expect(phaseCaption().getAttribute('aria-hidden')).toBe('true');
});

it('shows the 15-minute average with the total only', () => {
    render(
        <ChartAreaInteractive
            series={{ ...series('24h'), recent_average_ms: 240 }}
            phases={[]}
        />,
    );
    fireEvent.click(view('Phases'));
    expect(phaseCaption().textContent).toBe('5-minute maximum per phase');
});

it('keeps the card and says so in the plot box when the chart code cannot load', async () => {
    vi.doMock('@/components/response-time-plot', () => {
        throw new Error('Failed to fetch dynamically imported module');
    });
    render(
        <ChartAreaInteractive
            series={{
                ...series('24h'),
                points: [
                    {
                        time: '2026-11-29T12:00:00Z',
                        average_ms: 240,
                        p95_ms: 300,
                        failure_count: 0,
                        error_count: 0,
                        warning_count: 0,
                    },
                ],
            }}
            phases={[]}
        />,
    );
    expect((await screen.findByRole('alert')).textContent).toBe(
        'Could not load the chart. Refresh the page and try again.',
    );
    expect(view('Total').getAttribute('aria-checked')).toBe('true');
    vi.doUnmock('@/components/response-time-plot');
});

it('shows the total again after the phases chart could not load', async () => {
    vi.resetModules();
    vi.doMock('@/components/response-phase-chart', () => {
        throw new Error('Failed to fetch dynamically imported module');
    });
    vi.doMock('@/components/response-time-plot', () => ({
        ResponseTimePlot: () => <p>Total plot</p>,
    }));
    const { ChartAreaInteractive: Card } =
        await import('./chart-area-interactive');
    render(
        <Card
            series={{
                ...series('24h'),
                points: [
                    {
                        time: '2026-11-29T12:00:00Z',
                        average_ms: 240,
                        p95_ms: 300,
                        failure_count: 0,
                        error_count: 0,
                        warning_count: 0,
                    },
                ],
            }}
            phases={[]}
        />,
    );
    await screen.findByText('Total plot');
    fireEvent.click(view('Phases'));
    await screen.findByRole('alert');
    fireEvent.click(view('Total'));
    expect(await screen.findByText('Total plot')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
    vi.doUnmock('@/components/response-phase-chart');
    vi.doUnmock('@/components/response-time-plot');
});
