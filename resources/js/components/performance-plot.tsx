import { useTranslation } from 'react-i18next';
import {
    Area,
    CartesianGrid,
    ComposedChart,
    Line,
    ReferenceDot,
    XAxis,
    YAxis,
} from 'recharts';
import {
    ChartContainer,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import { useFormat } from '@/hooks/use-format';

export type PerformancePoint = {
    time: string;
    average: number | null;
    p95: number | null;
    usual: number | null;
    bandBase: number | null;
    band: number | null;
    marked: boolean;
    markedMedian: number | null;
};

/** The last 24 hourly averages with p95, the usual value and the noise band; PerformanceEvidence's card loads it. */
export function PerformancePlot({ data }: { data: PerformancePoint[] }) {
    const { t } = useTranslation();
    const format = useFormat();
    return (
        <ChartContainer
            className="h-[220px] w-full"
            config={{
                average: {
                    label: t('Hourly average'),
                    color: 'var(--chart-1)',
                },
                p95: {
                    label: 'p95',
                    color: 'var(--foreground-faint)',
                },
                usual: {
                    label: t('Usual'),
                    color: 'var(--muted-foreground)',
                },
            }}
        >
            <ComposedChart
                data={data}
                margin={{ left: 0, right: 10, top: 10, bottom: 0 }}
            >
                <CartesianGrid vertical={false} />
                <XAxis
                    dataKey="time"
                    tickFormatter={(time: string) =>
                        format.date(time, {
                            hour: '2-digit',
                            minute: '2-digit',
                            hourCycle: 'h23',
                        })
                    }
                    tickLine={false}
                    axisLine={false}
                    minTickGap={40}
                />
                <YAxis
                    width={48}
                    tickFormatter={(value: number) =>
                        format.milliseconds(value)
                    }
                    tickLine={false}
                    axisLine={false}
                />
                <ChartTooltip
                    isAnimationActive={false}
                    content={(tooltip) => (
                        <ChartTooltipContent
                            {...tooltip}
                            status={
                                data.find(
                                    (point) => point.time === tooltip.label,
                                )?.marked
                                    ? {
                                          state: 'warning',
                                          label: t('tooltip.above_usual'),
                                      }
                                    : undefined
                            }
                            subject={t('Response time')}
                            formatter={(value, name) => {
                                if (typeof value !== 'number')
                                    throw new Error(
                                        'Performance tooltip needs a numeric measurement.',
                                    );
                                return (
                                    <div className="flex w-full justify-between gap-4">
                                        <span>
                                            {name === 'average'
                                                ? t('Hourly average')
                                                : name === 'p95'
                                                  ? 'p95'
                                                  : t('Usual')}
                                        </span>
                                        <span className="font-mono">
                                            {format.milliseconds(value)}{' '}
                                            {t('ms')}
                                        </span>
                                    </div>
                                );
                            }}
                            labelFormatter={(value) => {
                                if (typeof value !== 'string')
                                    throw new Error(
                                        'Performance tooltip needs its hour timestamp.',
                                    );
                                return format.exact(value);
                            }}
                        />
                    )}
                />
                <Area
                    dataKey="bandBase"
                    stackId="usual-band"
                    stroke="none"
                    fill="transparent"
                    isAnimationActive={false}
                    legendType="none"
                    tooltipType="none"
                />
                <Area
                    dataKey="band"
                    stackId="usual-band"
                    stroke="none"
                    fill="var(--foreground-faint)"
                    fillOpacity={0.12}
                    isAnimationActive={false}
                    legendType="none"
                    tooltipType="none"
                />
                <Line
                    dataKey="usual"
                    stroke="var(--foreground-faint)"
                    strokeDasharray="3 3"
                    dot={false}
                    isAnimationActive={false}
                />
                <Line
                    dataKey="p95"
                    stroke="var(--foreground-faint)"
                    strokeWidth={1}
                    dot={false}
                    isAnimationActive={false}
                />
                <Line
                    dataKey="average"
                    stroke="var(--chart-1)"
                    strokeWidth={1.75}
                    dot={false}
                    isAnimationActive={false}
                />
                {data
                    .filter((point) => point.marked)
                    .map((point) => (
                        <ReferenceDot
                            key={point.time}
                            x={point.time}
                            y={point.markedMedian!}
                            r={3}
                            fill="var(--status-warn)"
                            stroke="none"
                        />
                    ))}
            </ComposedChart>
        </ChartContainer>
    );
}
