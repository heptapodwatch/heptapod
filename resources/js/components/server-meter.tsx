import { useTranslation } from 'react-i18next';
import { diskThreshold } from '@/components/server-values';
import { cn } from '@/lib/utils';

/** A usage meter's state against its alert threshold: fine, near it, or at or over it. */
export type ServerMeterTone = 'neutral' | 'warning' | 'failed';

type MeterSource = Pick<
    Heptapod.Addons.Servers.Data.ServerRowData,
    'held' | 'thresholds'
> & {
    issues: Pick<
        Heptapod.Addons.Servers.Data.ServerIssueData,
        'kind' | 'scope'
    >[];
};

/**
 * Failed while the alert's own issue is open; Warning while the level the alert holds is within 10 points below the
 * threshold (or over it before the issue opens); else neutral. `held` is null while a missed report or too short a
 * history breaks the streak, so one sample never colours a meter.
 */
export function meterTone(
    issueOpen: boolean,
    held: number | null | undefined,
    threshold: number,
): ServerMeterTone {
    if (issueOpen) return 'failed';
    return held != null && held >= threshold - 10 ? 'warning' : 'neutral';
}

/** RAM's meter state: the Low memory issue and the held RAM level. */
export const memoryTone = (server: MeterSource) =>
    meterTone(
        server.issues.some((issue) => issue.kind === 'memory_low'),
        server.held.memory,
        server.thresholds.memory_percent,
    );

/** A disk's meter state: the Almost full issue of that mount and its held level. */
export const diskTone = (server: MeterSource, mount: string) =>
    meterTone(
        server.issues.some(
            (issue) => issue.kind === 'disk_full' && issue.scope === mount,
        ),
        server.held.disks[mount],
        diskThreshold(server.thresholds, mount),
    );

const toneColor: Record<ServerMeterTone, string> = {
    neutral: 'var(--foreground)',
    warning: 'var(--status-warn)',
    failed: 'var(--status-down)',
};

export const meterToneText: Record<ServerMeterTone, string | undefined> = {
    neutral: undefined,
    warning: 'text-status-warn',
    failed: 'text-status-down',
};

const sizes = {
    list: { width: 72, height: 14, weight: 3, ring: 2.5 },
    strip: { width: 160, height: 20, weight: 4, ring: 3.25 },
};

const clamp = (value: number) => Math.min(100, Math.max(0, value));

/**
 * A share in use (RAM, disk) as an ink line over a 1 px track: ink while fine, the status colour near or over the
 * threshold. The threshold is a 1 px red tick that cuts the line, so a value over it runs through the cut; `marker` is
 * the other value as a small hollow ring (RAM now under its 24-hour peak, a disk's 24-hour peak over now). Near or over,
 * the word says it too, so colour is never the only signal. The list and the server page's summary use it; `strip` is
 * the summary's size with the number above.
 */
export function ServerMeter({
    value,
    marker,
    threshold,
    tone,
    label,
    text,
    failedWord,
    size = 'list',
}: {
    value: number;
    marker: number | null;
    threshold: number;
    tone: ServerMeterTone;
    /** The accessible name: what the line, the marker and the tick are. */
    label: string;
    /** The number shown next to the line. */
    text: string;
    /** The word at or over the threshold ("Almost full"). */
    failedWord: string;
    size?: 'list' | 'strip';
}) {
    const { t } = useTranslation();
    const { width, height, weight, ring } = sizes[size];
    const strip = size === 'strip';
    const mid = height / 2;
    const x = (percent: number) =>
        weight / 2 + ((width - weight) * clamp(percent)) / 100;
    const number = (
        <span
            className={cn(
                'font-mono tabular-nums',
                strip ? 'text-stat' : 'text-xs',
                meterToneText[tone],
            )}
        >
            {text}
        </span>
    );
    // The strip's line shrinks with a narrow column (a two-column card on a phone); the list's keeps its size.
    return (
        <span
            className={cn(
                'flex-col items-start gap-0.5',
                strip ? 'flex w-full max-w-40' : 'inline-flex',
            )}
        >
            <span
                role="img"
                aria-label={label}
                className={cn(
                    'gap-2',
                    strip
                        ? 'flex w-full flex-col items-start'
                        : 'inline-flex items-center',
                )}
            >
                {strip && number}
                <svg
                    width={strip ? undefined : width}
                    height={strip ? undefined : height}
                    viewBox={`0 0 ${width} ${height}`}
                    className={cn('block shrink-0', strip && 'h-auto w-full')}
                    aria-hidden
                >
                    <line
                        x1={x(0)}
                        x2={x(100)}
                        y1={mid}
                        y2={mid}
                        stroke="var(--foreground)"
                        strokeOpacity={0.22}
                        strokeWidth={1}
                    />
                    <line
                        data-part="value"
                        x1={x(0)}
                        x2={x(value)}
                        y1={mid}
                        y2={mid}
                        stroke={toneColor[tone]}
                        strokeOpacity={tone === 'neutral' ? 0.7 : 1}
                        strokeWidth={weight}
                        strokeLinecap="round"
                    />
                    {/* The cut: a card-coloured gap on both sides of the tick. */}
                    <line
                        x1={x(threshold)}
                        x2={x(threshold)}
                        y1={mid - weight / 2 - 0.5}
                        y2={mid + weight / 2 + 0.5}
                        stroke="var(--card)"
                        strokeWidth={3}
                    />
                    <line
                        data-part="threshold"
                        x1={x(threshold)}
                        x2={x(threshold)}
                        y1={1}
                        y2={height - 1}
                        stroke="var(--status-down)"
                        strokeWidth={1}
                    />
                    {marker !== null && (
                        <circle
                            data-part="marker"
                            cx={x(marker)}
                            cy={mid}
                            r={ring}
                            fill="var(--card)"
                            stroke="var(--foreground)"
                            strokeWidth={1.25}
                        />
                    )}
                </svg>
                {!strip && number}
            </span>
            {tone !== 'neutral' && (
                <span
                    className={cn(
                        'text-xs font-medium whitespace-nowrap',
                        meterToneText[tone],
                    )}
                >
                    {tone === 'failed'
                        ? failedWord
                        : t('servers.gauge.near_threshold')}
                </span>
            )}
        </span>
    );
}
