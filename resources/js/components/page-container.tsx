import { createContext, useContext, type ComponentProps } from 'react';
import { useWidthProbe } from '@/hooks/use-element-width';
import { cn } from '@/lib/utils';

/**
 * The width of the page's content column in px (the `@container/content` box of PageContainer or the rail's page
 * column); null until measured (tests, server: no layout). Sheets and dialogs are `content` containers for CSS only and
 * provide no width. Components that must decide in script what CSS cannot (which form of a navigation to render) read
 * it here, so they switch on the same width as the `@…/content:` classes, never on the viewport.
 */
const ContentWidthContext = createContext<number | null>(null);

export const ContentWidthProvider = ContentWidthContext.Provider;

export function useContentWidth(): number | null {
    return useContext(ContentWidthContext);
}

/**
 * The page's frame and the one `content` container: everything inside lays out by the room beside the sidebar. The
 * width is measured before the first paint and applied in the frame of a resize, so nothing that reads it shows a
 * wrong form.
 */
export function PageContainer({
    className,
    children,
    ...props
}: ComponentProps<'div'>) {
    const [probe, width] = useWidthProbe();
    return (
        <div
            data-page-container
            className={cn(
                '@container/content relative mx-auto flex w-full max-w-7xl min-w-0 flex-col gap-6 p-4 md:p-6',
                className,
            )}
            {...props}
        >
            {probe}
            <ContentWidthProvider value={width}>
                {children}
            </ContentWidthProvider>
        </div>
    );
}
