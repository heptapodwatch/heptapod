import { useTranslation } from 'react-i18next';
import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import {
    ChartContainer,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import { useFormat } from '@/hooks/use-format';

export type MonthlyUptimeMonth =
    Heptapod.Data.Ui.MonthlyUptimeData['months'][number] & {
        minutes: number;
    };

/** The interrupted minutes per month as bars; MonthlyUptime's card loads it with the chart library. */
export function MonthlyUptimePlot({
    months,
    monthLabel,
    percentage,
}: {
    months: MonthlyUptimeMonth[];
    monthLabel: (value: unknown, long?: boolean) => string;
    percentage: (value: number | null) => string;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    return (
        <ChartContainer
            className="aspect-auto h-40 w-full"
            config={{
                minutes: {
                    label: t('history.interrupted_minutes'),
                    color: 'var(--status-down)',
                },
            }}
            role="group"
            aria-label={t('history.monthly_uptime')}
        >
            <BarChart
                accessibilityLayer
                data={months}
                margin={{ left: 0, right: 8, top: 8, bottom: 0 }}
            >
                <CartesianGrid vertical={false} />
                <XAxis
                    dataKey="month"
                    tickLine={false}
                    axisLine={false}
                    minTickGap={16}
                    tickFormatter={(value) => monthLabel(value)}
                />
                <YAxis
                    width="auto"
                    tickLine={false}
                    axisLine={false}
                    allowDecimals={false}
                    domain={[0, (max: number) => Math.max(5, max)]}
                    tickFormatter={(value) => format.number(Number(value))}
                />
                <ChartTooltip
                    isAnimationActive={false}
                    content={(tooltip) => (
                        <ChartTooltipContent
                            {...tooltip}
                            subject={t('Uptime')}
                            labelFormatter={(value) => monthLabel(value, true)}
                            formatter={(_value, _name, item) => {
                                const month =
                                    item.payload as (typeof months)[number];
                                return (
                                    <div className="flex w-full justify-between gap-4">
                                        <span className="text-muted-foreground">
                                            {t('history.interrupted_minutes')}
                                        </span>
                                        <span className="font-mono tabular-nums">
                                            {month.interrupted_seconds > 0
                                                ? format.duration(
                                                      month.interrupted_seconds,
                                                  )
                                                : '0'}{' '}
                                            · {percentage(month.uptime)}
                                        </span>
                                    </div>
                                );
                            }}
                        />
                    )}
                />
                <Bar
                    dataKey="minutes"
                    fill="var(--color-minutes)"
                    radius={2}
                    isAnimationActive={false}
                />
            </BarChart>
        </ChartContainer>
    );
}
