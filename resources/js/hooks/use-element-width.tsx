import { useLayoutEffect, useState, type ReactElement } from 'react';
import { flushSync } from 'react-dom';

function contentWidth(element: Element, borderBoxWidth: number): number {
    const style = getComputedStyle(element);
    return (
        borderBoxWidth -
        (parseFloat(style.paddingLeft) || 0) -
        (parseFloat(style.paddingRight) || 0)
    );
}

/**
 * The content-box width of an element in px, measured before the first paint; null until measured (no element, or no
 * layout in tests and on the server). A resize lands in the next frame: the observed element may change its own size
 * when its content switches form, so applying it synchronously would end in a "ResizeObserver loop" error.
 */
export function useElementWidth(element: Element | null): number | null {
    const [width, setWidth] = useState<number | null>(null);
    useLayoutEffect(() => {
        if (!element) return;
        const measure = () => {
            if (element.clientWidth === 0) return;
            setWidth(contentWidth(element, element.clientWidth));
        };
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, [element]);
    return width;
}

/**
 * The content-box width of the probe's parent, which must be positioned, applied in the same frame as the resize. The
 * probe spans the parent at zero height, so its size follows only the parent's width: re-rendering the parent's
 * content inside the observer can never resize what is observed, and the switch never lags the CSS container queries.
 */
export function useWidthProbe(): [ReactElement, number | null] {
    const [probe, setProbe] = useState<HTMLDivElement | null>(null);
    const [width, setWidth] = useState<number | null>(null);
    useLayoutEffect(() => {
        const parent = probe?.parentElement;
        if (!probe || !parent) return;
        const measure = () => {
            if (probe.clientWidth === 0) return;
            setWidth(contentWidth(parent, probe.clientWidth));
        };
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(() => flushSync(measure));
        observer.observe(probe);
        return () => observer.disconnect();
    }, [probe]);
    return [
        <div
            key="width-probe"
            ref={setProbe}
            aria-hidden
            data-width-probe
            className="pointer-events-none invisible absolute inset-x-0 top-0 h-0"
        />,
        width,
    ];
}
