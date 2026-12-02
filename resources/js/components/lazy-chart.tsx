import {
    Component,
    lazy,
    Suspense,
    type ComponentType,
    type ReactNode,
} from 'react';
import InputError from '@/components/input-error';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';

class ChartLoadError extends Error {
    constructor(cause: unknown) {
        super('The chart could not load.', { cause });
    }
}

export type ChartName =
    | 'response-time'
    | 'monthly-uptime'
    | 'performance'
    | 'lighthouse';

const chartLoads = new Map<ChartName, () => Promise<unknown>>();

/**
 * Loads the named plots, so a page draws them on its first render instead of a skeleton (pages/sites/show.tsx `preload`).
 * Settles once all are loaded or failed; a failed load surfaces where the plot renders, in LazyChart.
 */
export function preloadCharts(names: ChartName[]): Promise<void> {
    return Promise.allSettled(
        names.map((name) => {
            const start = chartLoads.get(name);
            if (!start) throw new Error(`Unknown chart ${name}`);
            return start();
        }),
    ).then(() => undefined);
}

/** A plot component loaded on demand with the chart library; only a failed load is caught by LazyChart. */
export function lazyChart<Props extends object>(
    load: () => Promise<ComponentType<Props>>,
    name?: ChartName,
) {
    let loaded: ComponentType<Props> | undefined;
    let loading: Promise<ComponentType<Props>> | undefined;
    const start = () =>
        (loading ??= load().then(
            (component) => (loaded = component),
            (cause: unknown) => {
                throw new ChartLoadError(cause);
            },
        ));
    if (name) chartLoads.set(name, start);
    const Pending = lazy(() =>
        start().then((component) => ({ default: component })),
    );
    // Once loaded (by an earlier render or preloadCharts), the plot renders directly: no suspended frame.
    return function Chart(props: Props) {
        const Plot = loaded ?? Pending;
        return <Plot {...props} />;
    };
}

class ChartLoadBoundary extends Component<
    { className: string; children: ReactNode },
    { caught: { error: unknown } | null }
> {
    override state: { caught: { error: unknown } | null } = { caught: null };

    static getDerivedStateFromError(error: unknown) {
        return { caught: { error } };
    }

    override render() {
        const { caught } = this.state;
        if (!caught) return this.props.children;
        // Only a failed chunk load stays in the card; a plot's own error, whatever was thrown, stays loud.
        if (!(caught.error instanceof ChartLoadError)) throw caught.error;
        return (
            <InputError
                message="errors.chart_load_failed"
                className={cn(
                    'flex items-center justify-center text-center',
                    this.props.className,
                )}
            />
        );
    }
}

/**
 * The box of a lazily loaded plot inside a static chart card: the plot's own fixed size while it loads (`className`,
 * e.g. `h-64 w-full`), and a compact error in the same box if its code cannot load, so the card never shifts.
 */
export function LazyChart({
    className,
    children,
}: {
    className: string;
    children: ReactNode;
}) {
    return (
        <ChartLoadBoundary className={className}>
            <Suspense fallback={<Skeleton className={className} />}>
                {children}
            </Suspense>
        </ChartLoadBoundary>
    );
}
