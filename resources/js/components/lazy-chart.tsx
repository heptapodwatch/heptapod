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

/** A plot component loaded on demand with the chart library; only a failed load is caught by LazyChart. */
export function lazyChart<Props extends object>(
    load: () => Promise<ComponentType<Props>>,
) {
    return lazy(() =>
        load().then(
            (component) => ({ default: component }),
            (cause: unknown) => {
                throw new ChartLoadError(cause);
            },
        ),
    );
}

class ChartLoadBoundary extends Component<
    { className: string; children: ReactNode },
    { error: unknown }
> {
    override state: { error: unknown } = { error: null };

    static getDerivedStateFromError(error: unknown) {
        return { error };
    }

    override render() {
        // Only a failed chunk load stays in the card; a plot's own error stays loud.
        if (this.state.error instanceof ChartLoadError)
            return (
                <InputError
                    message="errors.chart_load_failed"
                    className={cn(
                        'flex items-center justify-center text-center',
                        this.props.className,
                    )}
                />
            );
        if (this.state.error) throw this.state.error;
        return this.props.children;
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
