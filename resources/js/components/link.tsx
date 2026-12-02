import { Link as InertiaLink } from '@inertiajs/react';
import type { ComponentProps } from 'react';

/**
 * Every in-app link: a GET link prefetches its page on hover (Inertia's cacheFor default in app.tsx), so the click shows
 * the page at once. A link whose visit writes (another method) never prefetches; `prefetch={false}` opts a GET out.
 */
export function Link({
    prefetch,
    ...props
}: ComponentProps<typeof InertiaLink>) {
    const method =
        typeof props.href === 'object' ? props.href.method : props.method;
    return (
        <InertiaLink
            prefetch={prefetch ?? (method ?? 'get').toLowerCase() === 'get'}
            {...props}
        />
    );
}
