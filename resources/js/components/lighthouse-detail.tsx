import {
    LighthouseMetricHistory,
    LighthouseTimingMetrics,
} from '@/components/lighthouse-timing-metrics';
import { LighthouseScoreHistory } from '@/components/lighthouse-score-history';

/** The Lighthouse check's timings, daily metric history and weekly scores below its evidence. */
export function LighthouseDetail({
    page,
}: {
    page: Heptapod.Data.Ui.CheckTabPageData;
}) {
    return (
        <>
            {page.history?.check_type === 'lighthouse' && (
                <LighthouseTimingMetrics
                    metrics={page.history.last_successful_metrics}
                    device={page.history.last_successful_device}
                />
            )}
            {page.daily_metric_history && (
                <LighthouseMetricHistory series={page.daily_metric_history} />
            )}
            {page.history?.check_type === 'lighthouse' &&
                page.history.scores && (
                    <LighthouseScoreHistory weeks={page.history.scores} />
                )}
        </>
    );
}
