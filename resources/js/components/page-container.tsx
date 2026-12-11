import {
    createContext,
    useContext,
    useLayoutEffect,
    useState,
    type ComponentProps,
} from 'react';
import { flushSync } from 'react-dom';
import { cn } from '@/lib/utils';

/**
 * The width of the page's content column in px (the `@container/content` box); null until measured (tests, server: no
 * layout). Components that must decide in script what CSS cannot (which form of a navigation to render) read it here,
 * so they switch on the same width as the `@…/content:` classes, never on the viewport.
 */
const ContentWidthContext = createContext<number | null>(null);

export const ContentWidthProvider = ContentWidthContext.Provider;

export function useContentWidth(): number | null {
    return useContext(ContentWidthContext);
}

/**
 * The page's frame and the one `content` container: everything inside lays out by the room beside the sidebar. The
 * width is measured before the first paint and on every resize, so nothing that reads it flashes a wrong form.
 */
export function PageContainer({
    className,
    children,
    ...props
}: ComponentProps<'div'>) {
    const [element, setElement] = useState<HTMLDivElement | null>(null);
    const [width, setWidth] = useState<number | null>(null);
    useLayoutEffect(() => {
        if (!element) return;
        const measure = () => {
            const style = getComputedStyle(element);
            const inner =
                element.clientWidth -
                parseFloat(style.paddingLeft) -
                parseFloat(style.paddingRight);
            if (element.clientWidth > 0) setWidth(inner);
        };
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        // Flushed: a resize switches the measured forms in the same frame as the CSS container queries.
        const observer = new ResizeObserver(() => flushSync(measure));
        observer.observe(element);
        return () => observer.disconnect();
    }, [element]);
    return (
        <div
            ref={setElement}
            data-page-container
            className={cn(
                '@container/content mx-auto flex w-full max-w-7xl min-w-0 flex-col gap-6 p-4 md:p-6',
                className,
            )}
            {...props}
        >
            <ContentWidthProvider value={width}>
                {children}
            </ContentWidthProvider>
        </div>
    );
}
