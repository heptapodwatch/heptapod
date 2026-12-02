import { usePage } from '@inertiajs/react';
import {
    createContext,
    use,
    useEffect,
    useState,
    type PropsWithChildren,
} from 'react';
import { calendarDay, zonedInstant } from '@/lib/date-time';

type ViewerClock = { timezone: string; today: number };

const ViewerClock = createContext<ViewerClock | null>(null);

const clockIn = (timezone: string): ViewerClock => ({
    timezone,
    today: calendarDay(new Date().toISOString(), timezone),
});

/**
 * The root layout of every page (`pageLayouts`, and pages that name their own layouts). Formatting components read the
 * timezone and the viewer's calendar day from here rather than from usePage(), so a page update re-renders them only
 * when the timezone changes, and one timer re-renders them at the viewer's midnight ("Today" becomes "Yesterday").
 */
export function ViewerTimezoneProvider({ children }: PropsWithChildren) {
    const timezone = usePage().props.timezone;
    const [stored, setClock] = useState(() => clockIn(timezone));
    const clock = stored.timezone === timezone ? stored : clockIn(timezone);
    if (clock !== stored) setClock(clock);
    useEffect(() => {
        const tomorrow = new Date(clock.today + 86_400_000)
            .toISOString()
            .slice(0, 10);
        const midnight = zonedInstant(`${tomorrow}T00:00`, clock.timezone);
        if (midnight === null) {
            throw new Error(`No midnight on ${tomorrow} in ${clock.timezone}`);
        }
        const timer = window.setTimeout(
            () => setClock(clockIn(clock.timezone)),
            Date.parse(midnight) - Date.now(),
        );
        return () => window.clearTimeout(timer);
    }, [clock]);
    return <ViewerClock value={clock}>{children}</ViewerClock>;
}

function useViewerClock(): ViewerClock {
    const clock = use(ViewerClock);
    if (clock === null) {
        throw new Error(
            'The viewer timezone needs ViewerTimezoneProvider, the root layout of every page',
        );
    }
    return clock;
}

/** The signed-in viewer's resolved timezone (user → instance), or the instance timezone for guests. */
export function useViewerTimezone(): string {
    return useViewerClock().timezone;
}

/** The viewer's current calendar day (`calendarDay` form); changes at the viewer's midnight. */
export function useViewerToday(): number {
    return useViewerClock().today;
}
