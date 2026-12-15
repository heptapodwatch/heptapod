import { router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import {
    CartesianGrid,
    ComposedChart,
    Line,
    ReferenceLine,
    XAxis,
    YAxis,
} from 'recharts';
import { DeployMarks } from '@/components/deploy-marks';
import { InfoTooltip } from '@/components/info-tooltip';
import { SectionHeading } from '@/components/section-heading';
import { SegmentedControl } from '@/components/segmented-control';
import { usePercentText } from '@/components/server-metrics';
import { diskThreshold } from '@/components/server-values';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
    type ChartConfig,
} from '@/components/ui/chart';
import { useFormat } from '@/hooks/use-format';

type History = Heptapod.Addons.Servers.Data.ServerPageData['history'];
type Metrics = Heptapod.Addons.Servers.Data.ServerMetricsData;
type ServerValues = Heptapod.Addons.Servers.Data.ServerValuesData;
type Thresholds = Heptapod.Addons.Servers.Data.ServerThresholdsData;
type Range = '24h' | '7d' | '14d';
type Point = { at: number; [series: string]: number | null };

// A time scale keeps the points at their true distance; the form-control guard reads `type=` as an input.
const timeAxis = { type: 'number', scale: 'time' } as const;
const diskColors = ['--chart-1', '--chart-3', '--chart-5', '--chart-2'];

/** The least-squares line through the daily low points, or null while they do not grow. */
function trend(lows: { at: number; used: number }[]) {
    if (lows.length < 2) return null;
    const meanX = lows.reduce((sum, low) => sum + low.at, 0) / lows.length;
    const meanY = lows.reduce((sum, low) => sum + low.used, 0) / lows.length;
    const slope =
        lows.reduce(
            (sum, low) => sum + (low.at - meanX) * (low.used - meanY),
            0,
        ) / lows.reduce((sum, low) => sum + (low.at - meanX) ** 2, 0);
    return slope > 0 ? (at: number) => meanY + slope * (at - meanX) : null;
}

/**
 * A disk level moves a few points over days: the axis spans its values, low points and threshold, in at most four even
 * steps (a 128 px chart drops ticks beyond that).
 */
function diskAxis(values: number[], threshold: number) {
    const from = Math.min(...values, threshold) - 5;
    const to = Math.max(...values, threshold) + 2;
    const step = [5, 10, 20, 25].find((size) => (to - from) / size <= 4) ?? 50;
    const low = Math.max(0, Math.floor(from / step) * step);
    const high = Math.min(100, Math.ceil(to / step) * step);
    return {
        domain: [low, high] as [number, number],
        ticks: Array.from(
            { length: Math.floor((high - low) / step) + 1 },
            (_, index) => low + index * step,
        ),
    };
}

/**
 * The server page's history: one half-width card per metric from 720 px of content (Waiting | Load per vCPU, CPU | RAM,
 * then one per disk), one column below, over one shared range (24 hours, 7 or 14 days) with one synced hover line.
 * Without PSI there is no Waiting card. Disk cards zoom to their data and show the daily low points; with a forecast,
 * the trend through them. The deploys of the server's sites mark the Waiting, Load, CPU and RAM cards.
 */
export function ServerMetricCharts({
    history,
    disks,
    values,
    thresholds,
    metrics,
    deploys = [],
}: {
    history: History;
    /** The disks to chart, fullest first (ServerRowData.disks). */
    disks: Heptapod.Addons.Servers.Data.ServerRowData['disks'];
    values: ServerValues;
    thresholds: Thresholds;
    metrics: Metrics;
    deploys?: Heptapod.Contracts.DeployMarkerData[];
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const percent = usePercentText();
    const [range, setRange] = useState(history.range as Range);
    const mounts = disks.map((disk) => disk.mount);
    const data: Point[] = history.points.map((point) => ({
        at: Date.parse(point.at),
        cpu: point.cpu,
        load: point.load,
        memory: point.memory,
        cpu_some: point.cpu_some,
        memory_some: point.memory_some,
        io_some: point.io_some,
        ...Object.fromEntries(
            mounts.map((mount, index) => [
                `disk${index}`,
                point.disks[mount] ?? null,
            ]),
        ),
    }));
    // The daily low points sit on the point at their day's start; the trend spans every point.
    mounts.forEach((mount, index) => {
        const lows = (history.lows[mount] ?? []).map((low) => ({
            at: Date.parse(low.at),
            used: low.used,
        }));
        for (const low of lows) {
            const point = data.find((item) => item.at === low.at);
            if (point) point[`low${index}`] = low.used;
        }
        const forecast = metrics.disks.find(
            (disk) => disk.mount === mount,
        )?.full_in_days;
        const line = forecast == null ? null : trend(lows);
        if (line)
            for (const point of data) point[`trend${index}`] = line(point.at);
    });
    // A deploy before the first point is left out rather than widening the axis; one in the last step sits on the last point.
    const deployAt = (time: string) => {
        const at = Date.parse(time);
        const first = data[0]?.at;
        const last = data.at(-1)?.at;
        return first === undefined ||
            last === undefined ||
            at < first ||
            at > last + history.step_seconds * 1000
            ? undefined
            : Math.min(at, last);
    };
    const tick = (value: number) => {
        const at = new Date(value).toISOString();
        return history.range === '24h'
            ? format.time(at)
            : format.date(at, { day: 'numeric', month: 'short' });
    };
    const chart = (
        key: string,
        title: string,
        description: string,
        config: ChartConfig,
        options: {
            domain: [number, number | 'auto'];
            unit: (value: number) => string;
            threshold?: number;
            ticks?: number[];
            dots?: string;
            dashed?: string;
            legend?: boolean;
            hint?: string;
            footer?: ReactNode;
            deploys?: boolean;
        },
    ) => (
        <Card key={key} className="min-w-0 gap-3">
            <CardHeader>
                <CardTitle className="inline-flex items-center gap-1">
                    {title}
                    {options.hint && <InfoTooltip>{options.hint}</InfoTooltip>}
                </CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent>
                <ChartContainer
                    className="aspect-auto h-32 w-full"
                    config={config}
                    aria-label={title}
                >
                    <ComposedChart
                        accessibilityLayer
                        syncId="server-metrics"
                        data={data}
                        margin={{ left: 0, right: 28, top: 8, bottom: 0 }}
                    >
                        <CartesianGrid vertical={false} />
                        <XAxis
                            dataKey="at"
                            {...timeAxis}
                            domain={['dataMin', 'dataMax']}
                            tickLine={false}
                            axisLine={false}
                            minTickGap={48}
                            tickFormatter={tick}
                        />
                        <YAxis
                            tickLine={false}
                            axisLine={false}
                            width={48}
                            domain={options.domain}
                            ticks={options.ticks}
                            tickFormatter={(value: number) =>
                                options.unit(value)
                            }
                        />
                        {options.threshold !== undefined && (
                            <ReferenceLine
                                y={options.threshold}
                                stroke="var(--status-down)"
                                strokeDasharray="4 4"
                                ifOverflow="extendDomain"
                            />
                        )}
                        <ChartTooltip
                            isAnimationActive={false}
                            content={(tooltip) => (
                                <ChartTooltipContent
                                    {...tooltip}
                                    subject={title}
                                    formatter={(value, name) => (
                                        <span key={String(name)}>
                                            {config[String(name)]?.label}:{' '}
                                            <span className="font-mono tabular-nums">
                                                {options.unit(Number(value))}
                                            </span>
                                        </span>
                                    )}
                                    labelFormatter={(value) =>
                                        format.timestamp(
                                            new Date(
                                                Number(value),
                                            ).toISOString(),
                                        )
                                    }
                                />
                            )}
                        />
                        {Object.keys(config).map((series) => (
                            <Line
                                key={series}
                                dataKey={series}
                                type="linear"
                                stroke={
                                    series === options.dots
                                        ? 'none'
                                        : `var(--color-${series})`
                                }
                                strokeDasharray={
                                    series === options.dashed
                                        ? '3 3'
                                        : undefined
                                }
                                strokeWidth={1.5}
                                dot={
                                    series === options.dots
                                        ? {
                                              r: 2.5,
                                              fill: 'var(--foreground)',
                                              stroke: 'none',
                                          }
                                        : data.length === 1
                                }
                                activeDot={series !== options.dashed}
                                connectNulls={series !== options.dots}
                                isAnimationActive={false}
                            />
                        ))}
                        {options.deploys && (
                            <DeployMarks
                                deploys={deploys}
                                at={deployAt}
                                showSite
                            />
                        )}
                        {options.legend && (
                            <ChartLegend content={<ChartLegendContent />} />
                        )}
                    </ComposedChart>
                </ChartContainer>
                {options.footer}
            </CardContent>
        </Card>
    );
    const percentAxis = {
        domain: [0, 100] as [number, number],
        ticks: [0, 50, 100],
        unit: percent,
    };
    return (
        <section className="@container/charts space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <SectionHeading>
                    {t('servers.metrics.charts_title')}
                </SectionHeading>
                <SegmentedControl
                    label={t('Time range')}
                    value={range}
                    onValueChange={(next) => {
                        setRange(next as Range);
                        router.reload({
                            only: ['history', 'deploys'],
                            data: { range: next },
                        });
                    }}
                    options={[
                        { value: '24h', label: t('24 hours') },
                        { value: '7d', label: t('7 days') },
                        { value: '14d', label: t('14 days') },
                    ]}
                />
            </div>
            {data.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('servers.history.empty')}
                </p>
            ) : (
                <div className="grid grid-cols-1 gap-4 @[720px]/charts:grid-cols-2">
                    {history.psi &&
                        chart(
                            'waiting',
                            t('servers.metrics.waiting'),
                            t('servers.metrics.waiting_description', {
                                threshold: percent(metrics.waiting_line),
                            }),
                            {
                                cpu_some: {
                                    label: t('servers.metrics.pressure_cpu'),
                                    color: 'var(--chart-1)',
                                },
                                memory_some: {
                                    label: t('servers.metrics.pressure_memory'),
                                    color: 'var(--chart-4)',
                                },
                                io_some: {
                                    label: t('servers.metrics.pressure_io'),
                                    color: 'var(--chart-3)',
                                },
                            },
                            {
                                domain: [0, 'auto'],
                                unit: percent,
                                threshold: metrics.waiting_line,
                                legend: true,
                                deploys: true,
                            },
                        )}
                    {chart(
                        'load',
                        t('servers.metrics.load_per_vcpu'),
                        t('servers.metrics.load_chart_description', {
                            now: format.number(values.load_5 / values.cores, {
                                maximumFractionDigits: 2,
                            }),
                            load: format.number(values.load_5, {
                                maximumFractionDigits: 2,
                            }),
                            cores: t('servers.gauge.cores', {
                                count: values.cores,
                                formattedCount: format.number(values.cores),
                            }),
                            threshold: format.number(thresholds.load_per_core),
                        }),
                        {
                            load: {
                                label: t('servers.metrics.load_per_vcpu'),
                                color: 'var(--chart-2)',
                            },
                        },
                        {
                            domain: [0, 'auto'],
                            unit: (value) =>
                                format.number(value, {
                                    maximumFractionDigits: 1,
                                }),
                            threshold: thresholds.load_per_core,
                            hint: t('servers.gauge.load_detail'),
                            deploys: true,
                        },
                    )}
                    {chart(
                        'cpu',
                        t('servers.history.cpu'),
                        t('servers.metrics.cpu_description', {
                            now: percent(values.cpu_used_percent),
                            cores: t('servers.gauge.cores', {
                                count: values.cores,
                                formattedCount: format.number(values.cores),
                            }),
                        }),
                        {
                            cpu: {
                                label: t('servers.gauge.cpu'),
                                color: 'var(--chart-2)',
                            },
                        },
                        { ...percentAxis, deploys: true },
                    )}
                    {chart(
                        'memory',
                        t('servers.history.memory'),
                        t('servers.metrics.peak_description', {
                            threshold: percent(thresholds.memory_percent),
                        }),
                        {
                            memory: {
                                label: t('servers.gauge.memory'),
                                color: 'var(--chart-2)',
                            },
                        },
                        {
                            ...percentAxis,
                            threshold: thresholds.memory_percent,
                            deploys: true,
                        },
                    )}
                    {mounts.map((mount, index) => {
                        const threshold = diskThreshold(thresholds, mount);
                        const forecast = metrics.disks.find(
                            (disk) => disk.mount === mount,
                        )?.full_in_days;
                        const axis = diskAxis(
                            data.flatMap((point) =>
                                [
                                    point[`disk${index}`],
                                    point[`low${index}`],
                                ].filter(
                                    (value): value is number =>
                                        typeof value === 'number',
                                ),
                            ),
                            threshold,
                        );
                        const label = t('servers.gauge.disk', { mount });
                        return chart(
                            `disk${index}`,
                            label,
                            t('servers.metrics.disk_description', {
                                threshold: percent(threshold),
                            }),
                            {
                                [`disk${index}`]: {
                                    label,
                                    color: `var(${diskColors[index % diskColors.length]})`,
                                },
                                [`low${index}`]: {
                                    label: t('servers.metrics.daily_low'),
                                    color: 'var(--foreground)',
                                },
                                ...(data.some(
                                    (point) => point[`trend${index}`] != null,
                                )
                                    ? {
                                          [`trend${index}`]: {
                                              label: t('servers.metrics.trend'),
                                              color: 'var(--status-warn)',
                                          },
                                      }
                                    : {}),
                            },
                            {
                                ...axis,
                                unit: percent,
                                threshold,
                                dots: `low${index}`,
                                dashed: `trend${index}`,
                                footer: forecast != null && (
                                    <p className="mt-2 text-xs text-status-warn">
                                        {t('servers.verdict.full_in', {
                                            resource: t(
                                                'servers.verdict.resource_disk',
                                                { mount },
                                            ),
                                            count: forecast,
                                            formattedCount:
                                                format.number(forecast),
                                        })}
                                    </p>
                                ),
                            },
                        );
                    })}
                </div>
            )}
        </section>
    );
}
