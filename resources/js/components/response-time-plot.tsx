import { useTranslation } from 'react-i18next';
import {
    Area,
    ComposedChart,
    Line,
    CartesianGrid,
    XAxis,
    YAxis,
} from 'recharts';
import { DeployMarks } from '@/components/deploy-marks';
import { HistorySampleMarks } from '@/components/history-sample-marks';
import {
    historySampleStatus,
    useHistorySampleSummary,
} from '@/components/history-sample-status';
import { InfoTooltip } from '@/components/info-tooltip';
import {
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import { useFormat } from '@/hooks/use-format';

type Range = Heptapod.Enums.ResponseTimeRange;

// Past 7 days the buckets are UTC days or weeks, so their dates are UTC dates.
const utcRanges: Range[] = ['30d', '90d', '1y', 'all'];
// With this few measured points, dots show they are single measurements rather than a long, even line.
const fewPoints = 3;

/** The response-time chart of one loaded range; ChartAreaInteractive's card loads it with the chart library. */
export function ResponseTimePlot({
    points,
    active,
    hasValues,
    deploys,
}: {
    points: Heptapod.Data.Ui.ResponseTimeSeriesData['points'];
    active: Range;
    hasValues: boolean;
    deploys: Heptapod.Data.Ui.ResponseTimeSeriesData['deploys'];
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const timeZone = utcRanges.includes(active) ? 'UTC' : undefined;
    const sampleSummary = useHistorySampleSummary(points);
    const marks = active === '24h';
    // Hourly points: one tick where a new local day starts, so no day repeats on the axis.
    const dayOf = (time: string) =>
        format.date(time, { day: 'numeric', month: 'short' });
    const dayTicks =
        active === '7d'
            ? points
                  .filter(
                      (point, index) =>
                          index > 0 &&
                          dayOf(point.time) !== dayOf(points[index - 1]!.time),
                  )
                  .map((point) => point.time)
            : undefined;
    const p95Label = (
        <span className="inline-flex items-center gap-0.5">
            {t('p95')}
            <InfoTooltip>
                {[
                    t('p95.hint'),
                    ...(active === 'all' ? [t('p95.weekly_hint')] : []),
                ].join(' ')}
            </InfoTooltip>
        </span>
    );
    // A deploy sits on the bucket that holds its instant; in a gap without a bucket (no runs) it is left out rather
    // than pinned to the bucket before. Deploys come with the 24-hour (5-minute buckets) and 7-day (hourly) ranges only.
    const bucketMs = active === '24h' ? 300_000 : 3_600_000;
    const bucketOf = (time: string) => {
        const at = Date.parse(time);
        const bucket = points.findLast((point) => Date.parse(point.time) <= at);
        return bucket && at < Date.parse(bucket.time) + bucketMs
            ? bucket.time
            : undefined;
    };
    const label = (value: unknown) => {
        if (typeof value !== 'string')
            throw new Error('Response chart requires a date label');
        if (active === '24h' || active === '7d') return format.exact(value);
        if (active === 'all')
            return t('response_time.week_of', {
                date: format.calendarDate(value, 'UTC'),
            });
        return format.calendarDate(value, 'UTC');
    };
    return (
        <ChartContainer
            className="aspect-auto h-64 w-full"
            config={{
                average_ms: {
                    label: t('Average'),
                    color: 'var(--chart-2)',
                },
                p95_ms: {
                    label: p95Label,
                    color: 'var(--chart-3)',
                },
            }}
            role="group"
            aria-label={[t('Response time'), sampleSummary]
                .filter(Boolean)
                .join(' · ')}
        >
            <ComposedChart
                accessibilityLayer
                data={points}
                margin={{ left: 0, right: 24, top: 8, bottom: 0 }}
            >
                <CartesianGrid vertical={false} />
                <XAxis
                    dataKey="time"
                    tickLine={false}
                    axisLine={false}
                    minTickGap={40}
                    ticks={dayTicks}
                    tickFormatter={(value) =>
                        format.date(String(value), {
                            timeZone,
                            ...(active === '24h'
                                ? {
                                      hour: '2-digit',
                                      minute: '2-digit',
                                  }
                                : active === 'all'
                                  ? {
                                        month: 'short',
                                        year: '2-digit',
                                    }
                                  : {
                                        day: 'numeric',
                                        month: 'short',
                                    }),
                        })
                    }
                />
                <YAxis
                    // Auto width keeps four-digit labels ("1,400") whole.
                    width="auto"
                    tickLine={false}
                    axisLine={false}
                    tickFormatter={(value) => format.number(Number(value))}
                    tick={hasValues}
                    // With no measured domain, Recharts needs an explicit display extent for error marks.
                    allowDataOverflow={!hasValues}
                    domain={[0, hasValues ? 'auto' : 1]}
                />
                <ChartTooltip
                    isAnimationActive={false}
                    content={(tooltip) => (
                        <ChartTooltipContent
                            {...tooltip}
                            status={
                                marks
                                    ? historySampleStatus(
                                          points.filter(
                                              (point) =>
                                                  point.time === tooltip.label,
                                          ),
                                          t,
                                      )
                                    : undefined
                            }
                            subject={t('Response time')}
                            labelFormatter={label}
                            formatter={(value, name) => (
                                <div className="flex w-full justify-between gap-4">
                                    <span className="text-muted-foreground">
                                        {t(
                                            name === 'p95_ms'
                                                ? 'p95'
                                                : 'Average',
                                        )}
                                    </span>
                                    <span className="font-mono tabular-nums">
                                        {format.milliseconds(Number(value))}{' '}
                                        {t('ms')}
                                    </span>
                                </div>
                            )}
                        />
                    )}
                />
                <ChartLegend content={<ChartLegendContent />} />
                {marks && <HistorySampleMarks points={points} />}
                <Area
                    dataKey="average_ms"
                    type="linear"
                    stroke="var(--color-average_ms)"
                    fill="var(--color-average_ms)"
                    fillOpacity={0.08}
                    strokeWidth={1.5}
                    isAnimationActive={false}
                    dot={
                        points.filter((point) => point.average_ms !== null)
                            .length <= fewPoints
                    }
                />
                <Line
                    dataKey="p95_ms"
                    type="linear"
                    stroke="var(--color-p95_ms)"
                    strokeDasharray="3 3"
                    isAnimationActive={false}
                    dot={
                        points.filter((point) => point.p95_ms !== null)
                            .length <= fewPoints
                    }
                />
                {/* Above the series, so the whole band takes the pointer. */}
                <DeployMarks deploys={deploys} at={bucketOf} />
            </ComposedChart>
        </ChartContainer>
    );
}
