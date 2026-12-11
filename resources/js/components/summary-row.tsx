import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { rowTargetClass } from '@/components/entity-link';
import { Link } from '@/components/link';
import { cn } from '@/lib/utils';

/**
 * A short summary list inside a card: what needs attention, open issues, the newest incidents. The list is its rows'
 * `summary` container: a row lays out by the card's width, wherever the card sits.
 */
export function SummaryList({ children }: { children: ReactNode }) {
    return (
        <ul className="@container/summary divide-y divide-border-soft">
            {children}
        </ul>
    );
}

/**
 * One row of a summary list: its state, what it is, and when. The whole row opens it. The badges share a column, so
 * the texts of a list line up: in a narrow list as wide as the longest German state word, from 28rem of list width
 * also a server issue's name. In a narrow list the time sits under the text, and the chevron stays at the right edge:
 * nothing wraps onto a line of its own.
 */
export function SummaryRow({
    href,
    badge,
    children,
    meta,
    dense = false,
    current = false,
}: {
    href: string;
    badge: ReactNode;
    /** What the row is: one or two lines of text. */
    children: ReactNode;
    /** When, or for how long. */
    meta?: ReactNode;
    /** One-line rows (incidents) are lower than two-line rows. */
    dense?: boolean;
    /** The row of the thing the page shows (the incident in its check page). */
    current?: boolean;
}) {
    return (
        <li>
            {/* The row body does not prefetch: sweeping the pointer over a list would request one page per row. */}
            <Link
                href={href}
                prefetch={false}
                aria-current={current || undefined}
                className={cn(
                    rowTargetClass,
                    current && 'bg-accent',
                    'grid grid-cols-[7.5rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 px-4 @md/summary:grid-cols-[9rem_minmax(0,1fr)_auto_auto]',
                    dense ? 'py-2.5' : 'py-3',
                )}
            >
                <span className="min-w-0">{badge}</span>
                <span className="min-w-0">{children}</span>
                {meta !== undefined && (
                    <span className="col-start-2 row-start-2 font-mono text-xs text-muted-foreground tabular-nums @md/summary:col-start-3 @md/summary:row-start-1">
                        {meta}
                    </span>
                )}
                <ChevronRight
                    aria-hidden
                    className="col-start-3 row-span-2 row-start-1 size-4 text-muted-foreground @md/summary:col-start-4 @md/summary:row-span-1"
                />
            </Link>
        </li>
    );
}
