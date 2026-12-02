import { usePage } from '@inertiajs/react';
import { createContext, use, type PropsWithChildren } from 'react';

const ViewerTimezone = createContext<string | null>(null);

/**
 * The root layout of every page (`pageLayouts`, and pages that name their own layouts). Formatting components read the
 * timezone from here rather than from usePage(), so a page update re-renders them only when the timezone changes.
 */
export function ViewerTimezoneProvider({ children }: PropsWithChildren) {
    return (
        <ViewerTimezone value={usePage().props.timezone}>
            {children}
        </ViewerTimezone>
    );
}

/** The signed-in viewer's resolved timezone (user → instance), or the instance timezone for guests. */
export function useViewerTimezone(): string {
    const timezone = use(ViewerTimezone);
    if (timezone === null) {
        throw new Error(
            'useViewerTimezone needs ViewerTimezoneProvider, the root layout of every page',
        );
    }
    return timezone;
}
