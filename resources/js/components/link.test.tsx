import { cleanup, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { Link } from './link';

// The rendered link exposes the prefetch decision it hands to Inertia.
vi.mock('@inertiajs/react', () => ({
    Link: ({
        prefetch,
        method: _method,
        ...props
    }: ComponentProps<'a'> & { prefetch?: boolean; method?: string }) => (
        <a data-prefetch={String(prefetch)} {...props} />
    ),
}));
afterEach(cleanup);

it('prefetches page links on hover but never a write or a page whose response runs probes or reads remote storage', () => {
    render(
        <>
            <Link href="/sites/3">Site</Link>
            <Link href="/settings/system">System health</Link>
            <Link href="/settings/updates?backup_archives_page=2">Updates</Link>
            <Link href="/logout" method="post">
                Log out
            </Link>
            <Link href="/sites" prefetch={false}>
                Sites
            </Link>
        </>,
    );
    const prefetch = (name: string) =>
        screen.getByRole('link', { name }).dataset.prefetch;
    expect(prefetch('Site')).toBe('true');
    expect(prefetch('System health')).toBe('false');
    expect(prefetch('Updates')).toBe('false');
    expect(prefetch('Log out')).toBe('false');
    expect(prefetch('Sites')).toBe('false');
});
