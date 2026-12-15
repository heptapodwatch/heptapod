import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { ChartRangeControl } from '@/components/chart-range-control';
import { lazyChart, LazyChart } from '@/components/lazy-chart';
import { SegmentedControl } from '@/components/segmented-control';
import { Skeleton } from '@/components/ui/skeleton';
import { useFormat } from '@/hooks/use-format';
import { cn } from '@/lib/utils';

type Range = Heptapod.Enums.ResponseTimeRange;

const ranges: { key: Range; caption: string }[] = [
    {
        key: '24h',
        caption: 'response_time.five_minute_values',
    },
    { key: '7d', caption: 'response_time.hourly_values' },
    { key: '30d', caption: 'response_time.daily_values' },
    { key: '90d', caption: 'response_time.daily_values' },
    { key: '1y', caption: 'response_time.daily_values' },
    {
        key: 'all',
        caption: 'response_time.weekly_values',
    },
];
// The chart library loads with a plot, not with the card around it, so the card's layout never waits for it.
const ResponseTimePlot = lazyChart(
    () =>
        import('@/components/response-time-plot').then(
            (module) => module.ResponseTimePlot,
        ),
    'response-time',
);
const ResponsePhaseChart = lazyChart(() =>
    import('@/components/response-phase-chart').then(
        (module) => module.ResponsePhaseChart,
    ),
);

/**
 * The uptime check's response time: the total for one range at a time, loaded by a partial reload of `response_time`,
 * or its phases, which are kept for 24 hours only.
 */
export function ChartAreaInteractive({
    series,
    phases,
}: {
    series: Heptapod.Data.Ui.ResponseTimeSeriesData;
    phases: Heptapod.Data.Ui.MetricSeriesData[];
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const [loading, setLoading] = useState<Range | null>(null);
    const [phasesChosen, setPhasesChosen] = useState(false);
    const active = series.key;
    // Derived from the loaded range, so a failed reload can never leave Phases showing past 24 hours.
    const view = phasesChosen && active === '24h' ? 'phases' : 'total';
    const selected = loading ?? active;
    const caption = ranges.find((range) => range.key === active)?.caption;
    if (!caption) throw new Error('Unknown response-time range');
    const points = series.points;
    const hasValues = points.some(
        (point) => point.average_ms !== null || point.p95_ms !== null,
    );
    const marks = active === '24h';
    const isEmpty =
        !hasValues &&
        !(
            marks &&
            points.some(
                (point) =>
                    point.failure_count > 0 ||
                    point.error_count > 0 ||
                    point.warning_count > 0,
            )
        );
    const select = (value: string) => {
        const range = ranges.find((item) => item.key === value);
        if (!range) throw new Error('Unknown response-time range');
        if (range.key === selected) return;
        if (range.key !== '24h') setPhasesChosen(false);
        router.reload({
            only: ['response_time'],
            data: { response_range: range.key },
            onStart: () => setLoading(range.key),
            onFinish: () => setLoading(null),
        });
    };
    return (
        <Card className="@container/card min-w-0" data-response-chart>
            <CardHeader>
                <CardTitle>{t('Response time')}</CardTitle>
                {/* Both captions share one cell, so switching views never changes the header height. */}
                <CardDescription className="grid">
                    {(
                        [
                            ['total', caption],
                            ['phases', 'response_time.phase_values'],
                        ] as const
                    ).map(([key, text]) => (
                        <span
                            key={key}
                            className={cn(
                                '[grid-area:1/1]',
                                key !== view && 'invisible',
                            )}
                            aria-hidden={key !== view || undefined}
                        >
                            {t(text)}
                            {key === 'total' &&
                                series.recent_average_ms !== null && (
                                    <>
                                        {' '}
                                        · {t('Last 15 minutes')}:{' '}
                                        {format.milliseconds(
                                            series.recent_average_ms,
                                        )}{' '}
                                        {t('ms')}
                                    </>
                                )}
                        </span>
                    ))}
                </CardDescription>
                <CardAction>
                    <SegmentedControl
                        label={t('response_time.view')}
                        value={view}
                        onValueChange={(next) =>
                            setPhasesChosen(next === 'phases')
                        }
                        options={[
                            { value: 'total', label: t('response_time.total') },
                            {
                                value: 'phases',
                                label: t('Phases'),
                                disabledReason:
                                    active === '24h'
                                        ? undefined
                                        : t('response_time.phases_kept'),
                            },
                        ]}
                    />
                    <ChartRangeControl
                        ranges={ranges.map((range) => range.key)}
                        value={selected}
                        onValueChange={select}
                    />
                </CardAction>
            </CardHeader>
            <CardContent>
                {loading ? (
                    <Skeleton aria-busy="true" className="h-64 w-full" />
                ) : view === 'phases' ? (
                    // Keyed per view: a failed Phases load must not stay in Total's box.
                    <LazyChart key="phases" className="h-64 w-full">
                        <ResponsePhaseChart series={phases} />
                    </LazyChart>
                ) : isEmpty ? (
                    <p className="flex h-64 items-center justify-center text-center text-sm text-muted-foreground">
                        {t('No measurements in this range yet')}
                    </p>
                ) : (
                    <LazyChart key="total" className="h-64 w-full">
                        <ResponseTimePlot
                            points={points}
                            active={active}
                            hasValues={hasValues}
                            deploys={series.deploys}
                        />
                    </LazyChart>
                )}
            </CardContent>
        </Card>
    );
}
