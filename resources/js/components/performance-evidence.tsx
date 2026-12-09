import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { lazyChart, LazyChart } from '@/components/lazy-chart';
import type { PerformancePoint } from '@/components/performance-plot';
import { EvidenceFacts } from '@/components/evidence-facts';
import { useFormat } from '@/hooks/use-format';

const PerformancePlot = lazyChart(
    () =>
        import('@/components/performance-plot').then(
            (module) => module.PerformancePlot,
        ),
    'performance',
);

export function PerformanceEvidence({
    page,
}: {
    page: Heptapod.Data.Ui.CheckTabPageData;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const averages = page.metrics.find(
        (series) => series.key === 'performance.hourly_average',
    );
    const baseline = page.metrics.find(
        (series) => series.key === 'previous_average_response_time_in_ms',
    );
    const usualByHour = new Map<string, number | null>();
    for (const point of baseline?.points ?? [])
        usualByHour.set(
            new Date(point.time).toISOString().slice(0, 13),
            point.value,
        );
    const p95ByTime = new Map(
        page.response_p95_hourly?.points.map((point) => [
            point.time,
            point.value,
        ]),
    );
    const noise = page.performance_noise;
    if (!noise)
        throw new Error('Performance needs its server-provided noise rules.');
    const limitsByTime = new Map(
        noise.points.map((point) => [point.time, point]),
    );
    const data = (averages?.points ?? [])
        .slice(-24)
        .map((point): PerformancePoint => {
            const usual =
                usualByHour.get(
                    new Date(point.time).toISOString().slice(0, 13),
                ) ?? null;
            const limit = limitsByTime.get(point.time);
            return {
                time: point.time,
                average: point.value,
                p95: p95ByTime.get(point.time) ?? null,
                usual,
                bandBase: limit?.baseline ?? null,
                band: limit ? limit.threshold - limit.baseline : null,
                marked: limit?.marked === true,
                markedMedian: limit?.median ?? null,
            };
        });
    const latest = data.findLast((point) => point.average !== null);
    const slow = page.performance_slow_responses;
    return (
        <Card className="overflow-hidden" data-performance-evidence>
            <CardHeader>
                <CardTitle>{t('Response time')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
                {latest ? (
                    <LazyChart className="h-[220px] w-full">
                        <PerformancePlot data={data} />
                    </LazyChart>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {t('No measured response time')}
                    </p>
                )}
                <EvidenceFacts
                    rows={[
                        {
                            label: t('Hourly average'),
                            value:
                                latest?.average == null
                                    ? '—'
                                    : `${format.milliseconds(latest.average)} ${t('ms')}`,
                            mono: true,
                        },
                        {
                            label: t('p95'),
                            hint: t('p95.hint'),
                            value:
                                latest?.p95 == null
                                    ? '—'
                                    : `${format.milliseconds(latest.p95)} ${t('ms')}`,
                            mono: true,
                        },
                        {
                            label: t('Usual'),
                            value:
                                latest?.usual == null
                                    ? t('Not enough baseline history')
                                    : `${format.milliseconds(latest.usual)} ${t('ms')}`,
                            mono: latest?.usual != null,
                        },
                        ...(slow
                            ? [
                                  {
                                      label: t('Slow responses, 24 h'),
                                      hint: t('slow_responses.hint'),
                                      value:
                                          slow.sample_count === 0
                                              ? '—'
                                              : t('slow_responses.count', {
                                                    slow: format.number(
                                                        slow.slow_count,
                                                    ),
                                                    total: format.number(
                                                        slow.sample_count,
                                                    ),
                                                    limit: format.milliseconds(
                                                        slow.limit_ms,
                                                    ),
                                                }),
                                      mono: true,
                                  },
                              ]
                            : []),
                        ...(slow?.slowest.length
                            ? [
                                  {
                                      label: t('Slowest'),
                                      value: (
                                          <ul className="space-y-0.5">
                                              {slow.slowest.map((sample) => (
                                                  <li key={sample.time}>
                                                      <AbsoluteTime
                                                          value={sample.time}
                                                          mode="listTime"
                                                      />{' '}
                                                      ·{' '}
                                                      {format.milliseconds(
                                                          sample.ms,
                                                      )}{' '}
                                                      {t('ms')}
                                                  </li>
                                              ))}
                                          </ul>
                                      ),
                                      mono: true,
                                  },
                              ]
                            : []),
                    ]}
                />
                <p className="text-xs text-muted-foreground">
                    {t('7-day median for the same UTC hour')}
                </p>
            </CardContent>
        </Card>
    );
}
