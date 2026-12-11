import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { rowTargetClass } from '@/components/entity-link';
import { Link } from '@/components/link';
import { cn } from '@/lib/utils';

/** A short summary list inside a card: what needs attention, open issues, the newest incidents. */
export function SummaryList({ children }: { children: ReactNode }) {
    return <ul className="divide-y divide-border-soft">{children}</ul>;
}

/**
 * One row of a summary list: its state, what it is, and when. The whole row opens it. From sm up the badges share a
 * column, so the texts of a list line up. Below sm the time sits under the text, and the chevron stays at the right
 * edge: nothing wraps onto a line of its own.
 */
export function SummaryRow({
    href,
    badge,
    children,
    meta,
    wideBadge = false,
    dense = false,
}: {
    href: string;
    badge: ReactNode;
    /** What the row is: one or two lines of text. */
    children: ReactNode;
    /** When, or for how long. */
    meta?: ReactNode;
    /** Badges with a free label (a server issue's name) need a wider column than state words. */
    wideBadge?: boolean;
    /** One-line rows (incidents) are lower than two-line rows. */
    dense?: boolean;
}) {
    return (
        <li>
            {/* The row body does not prefetch: sweeping the pointer over a list would request one page per row. */}
            <Link
                href={href}
                prefetch={false}
                className={cn(
                    rowTargetClass,
                    'grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 px-4',
                    wideBadge
                        ? 'sm:grid-cols-[9rem_minmax(0,1fr)_auto_auto]'
                        : 'sm:grid-cols-[7rem_minmax(0,1fr)_auto_auto]',
                    dense ? 'py-2.5' : 'py-3',
                )}
            >
                <span className="min-w-0">{badge}</span>
                <span className="min-w-0">{children}</span>
                {meta !== undefined && (
                    <span className="col-start-2 row-start-2 font-mono text-xs text-foreground-faint tabular-nums sm:col-start-3 sm:row-start-1">
                        {meta}
                    </span>
                )}
                <ChevronRight
                    aria-hidden
                    className="col-start-3 row-span-2 row-start-1 size-4 text-muted-foreground sm:col-start-4 sm:row-span-1"
                />
            </Link>
        </li>
    );
}
