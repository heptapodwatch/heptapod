import { expect, it, vi } from 'vitest';
import { ViewerTimezoneProvider } from '@/hooks/use-viewer-timezone';
import { pageLayouts } from './page-layouts';

vi.unmock('@/hooks/use-viewer-timezone');
// Some layout and page modules read media queries while loading.
vi.hoisted(() => {
    window.matchMedia = vi.fn().mockReturnValue({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
});

const pages = import.meta.glob<{ layout?: unknown }>(
    ['../pages/**/*.tsx', '!**/*.test.tsx'],
    { import: 'default' },
);

it('renders every page under ViewerTimezoneProvider, so no formatting component can miss the timezone', async () => {
    const roots = await Promise.all(
        Object.entries(pages).map(async ([path, load]) => {
            const name = path.replace(/^\.\.\/pages\/|\.tsx$/g, '');
            const own = (await load()).layout;
            // Inertia applies a page's props object to the default layouts; any other own layout replaces them.
            const layouts =
                own === undefined ||
                (typeof own === 'object' && !Array.isArray(own))
                    ? pageLayouts(name)
                    : [own].flat();
            return [name, layouts[0] === ViewerTimezoneProvider] as const;
        }),
    );

    expect(roots.map(([name]) => name)).toEqual(
        expect.arrayContaining([
            'auth/login',
            'auth/verify-email',
            'sites/index',
        ]),
    );
    expect(roots.filter(([, provided]) => !provided)).toEqual([]);
});
