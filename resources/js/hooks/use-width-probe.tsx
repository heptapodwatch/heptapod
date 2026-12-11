import { useLayoutEffect, useState, type ReactElement } from 'react';
import { flushSync } from 'react-dom';

/**
 * The content-box width of the probe's positioned ancestor, for the few components whose form depends on what they
 * hold, not on a fixed width (heptapod-ui-rules Content width): the filter bar, the page header and card toolbars.
 * Render the probe inside that ancestor. It spans it at zero height, so its size follows only the ancestor's width:
 * a component that switches form inside the observer changes heights, never what is observed, so the width applies in
 * the frame of the resize without a "ResizeObserver loop". Measured before the first paint; null without layout
 * (tests, server).
 */
export function useWidthProbe(): [ReactElement, number | null] {
    const [probe, setProbe] = useState<HTMLDivElement | null>(null);
    const [width, setWidth] = useState<number | null>(null);
    useLayoutEffect(() => {
        if (!probe) return;
        const measure = () => {
            const frame = probe.offsetParent;
            if (!frame || probe.clientWidth === 0) return;
            const style = getComputedStyle(frame);
            setWidth(
                probe.clientWidth -
                    (parseFloat(style.paddingLeft) || 0) -
                    (parseFloat(style.paddingRight) || 0),
            );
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
