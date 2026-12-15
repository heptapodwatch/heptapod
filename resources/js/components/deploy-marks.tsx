import { useRef, useState, type FocusEvent, type KeyboardEvent } from 'react';
import { ReferenceArea, ReferenceLine } from 'recharts';
import {
    Tooltip,
    TooltipContent,
    TooltipDetails,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useDeployFacts, useDeployTitle } from '@/hooks/use-deploy-text';
import { useFormat } from '@/hooks/use-format';

type Deploy = Heptapod.Contracts.DeployMarkerData;
type AxisValue = string | number;

const ink = 'var(--muted-foreground)';
const failedInk = 'var(--status-down)';

/**
 * A mark's look by outcome: a failed deploy in the failure colour; a not-finished one a long-dashed neutral line of its own;
 * an end found by the checks an approximate band with a dashed edge; otherwise the plain band, or the short-dashed line
 * of a deploy whose end is not known (yet).
 */
function markStyle(deploy: Deploy) {
    return {
        stroke: deploy.status === 'failed' ? failedInk : ink,
        dash: deploy.status === 'not_finished' ? '6 3' : '2 2',
        bandDash: deploy.end_source === 'heuristic' ? '3 2' : undefined,
        fillOpacity: deploy.status === 'failed' ? 0.18 : 0.12,
    };
}

function DeployTooltip({
    deploy,
    showSite,
    children,
}: {
    deploy: Deploy;
    showSite: boolean;
    children: React.ReactElement;
}) {
    const format = useFormat();
    const title = useDeployTitle()(deploy);
    const facts = [
        ...(showSite ? [deploy.site_name] : []),
        format.exact(deploy.started_at),
        useDeployFacts()(deploy),
    ];
    return (
        <Tooltip>
            <TooltipTrigger asChild>{children}</TooltipTrigger>
            <TooltipContent side="right" className="max-w-72">
                <TooltipDetails subject={title} facts={facts} />
            </TooltipContent>
        </Tooltip>
    );
}

/**
 * Deploys on a chart (InstanceFeature::Deploys): a thin band from start to end, a line while the end is unknown or within
 * one point, styled by outcome (markStyle). `at` places a time on the chart's x axis (a bucket key or a timestamp); deploys outside the axis are left out.
 * With `showSite` (a server's charts) the tooltip names the site. One mark is in the tab order; arrow keys move between
 * them, as between the sample marks.
 */
export function DeployMarks({
    deploys,
    at,
    showSite = false,
}: {
    deploys: Deploy[];
    at: (time: string) => AxisValue | undefined;
    showSite?: boolean;
}) {
    const title = useDeployTitle();
    const [focused, setFocused] = useState(0);
    const triggers = useRef<(SVGElement | null)[]>([]);
    const placed = deploys.flatMap((deploy) => {
        const from = at(deploy.started_at);
        return from === undefined
            ? []
            : [
                  {
                      deploy,
                      from,
                      to: deploy.finished_at
                          ? at(deploy.finished_at)
                          : undefined,
                  },
              ];
    });
    const mark = (index: number, deploy: Deploy) => ({
        ref: (element: SVGElement | null) => {
            triggers.current[index] = element;
        },
        role: 'img',
        'aria-label': showSite
            ? `${title(deploy)} · ${deploy.site_name}`
            : title(deploy),
        tabIndex: index === Math.min(focused, placed.length - 1) ? 0 : -1,
        // The chart's own keyboard layer would show its first point's tooltip beside this one.
        onFocus: (event: FocusEvent<SVGElement>) => {
            event.stopPropagation();
            setFocused(index);
        },
        onKeyDown: (event: KeyboardEvent<SVGElement>) => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
            event.preventDefault();
            event.stopPropagation();
            triggers.current[
                Math.max(
                    0,
                    Math.min(
                        placed.length - 1,
                        index + (event.key === 'ArrowRight' ? 1 : -1),
                    ),
                )
            ]?.focus();
        },
        'data-deploy-mark': deploy.status ?? deploy.end_source ?? 'open',
        stroke: markStyle(deploy).stroke,
    });
    return placed.map(({ deploy, from, to }, index) => {
        const style = markStyle(deploy);
        return to === undefined || to === from ? (
            <ReferenceLine
                key={deploy.id}
                x={from}
                stroke={style.stroke}
                strokeDasharray={style.dash}
                shape={({ x1, y1, x2, y2 }) => (
                    <DeployTooltip deploy={deploy} showSite={showSite}>
                        <line
                            {...mark(index, deploy)}
                            x1={x1}
                            y1={y1}
                            x2={x2}
                            y2={y2}
                            strokeWidth={1.5}
                            strokeDasharray={style.dash}
                        />
                    </DeployTooltip>
                )}
            />
        ) : (
            <ReferenceArea
                key={deploy.id}
                x1={from}
                x2={to}
                ifOverflow="hidden"
                shape={({ x, y, width, height }) => (
                    <DeployTooltip deploy={deploy} showSite={showSite}>
                        <rect
                            {...mark(index, deploy)}
                            x={x}
                            y={y}
                            width={Math.max(Number(width), 2)}
                            height={height}
                            fill={style.stroke}
                            fillOpacity={style.fillOpacity}
                            strokeOpacity={0.5}
                            strokeDasharray={style.bandDash}
                        />
                    </DeployTooltip>
                )}
            />
        );
    });
}
