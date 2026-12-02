import { Link as InertiaLink } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { edit as systemHealth } from '@/routes/settings/system';
import { edit as updatesAndBackups } from '@/routes/settings/updates';

/**
 * Pages whose response does outbound or expensive work, so a hover alone must not request them: System health probes the
 * browser services (up to 3 s each), Updates & backups lists the backup disk, which may be remote storage.
 */
const noHoverPrefetch = new Set([systemHealth.url(), updatesAndBackups.url()]);

/**
 * Every in-app link: a GET link prefetches its page on hover (Inertia's cacheFor default in app.tsx), so the click shows
 * the page at once. A link whose visit writes (another method) or whose page is in noHoverPrefetch never prefetches;
 * `prefetch={false}` opts out another GET.
 */
export function Link({
    prefetch,
    ...props
}: ComponentProps<typeof InertiaLink>) {
    const url =
        (typeof props.href === 'object' ? props.href.url : props.href) ?? '';
    const method =
        typeof props.href === 'object' ? props.href.method : props.method;
    return (
        <InertiaLink
            prefetch={
                prefetch ??
                ((method ?? 'get').toLowerCase() === 'get' &&
                    !noHoverPrefetch.has(url.replace(/[?#].*/s, '')))
            }
            {...props}
        />
    );
}
