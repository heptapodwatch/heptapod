import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import type { TooltipDetailsProps } from '@/components/ui/tooltip';
import { statusLabels } from '@/lib/status';

// Kept apart from the marks so the Sparkline and the chart cards do not load the chart library's ReferenceLine.
export type Sample = {
    time: string;
    failure_count: number;
    error_count: number;
    warning_count: number;
    failure_status?: Heptapod.Enums.BucketStatus | null;
};

export function historySampleStatus(
    points: readonly Sample[],
    t: TFunction,
    failureState: 'down' | 'failed' = 'down',
    scope: 'bucket' | 'range' = 'bucket',
): TooltipDetailsProps['status'] {
    const counts = points.reduce(
        (total, point) => ({
            failure: total.failure + point.failure_count,
            error: total.error + point.error_count,
            warning: total.warning + point.warning_count,
        }),
        { failure: 0, error: 0, warning: 0 },
    );
    const summary = [
        counts.failure > 0 &&
            t(
                scope === 'bucket'
                    ? 'sparkline.bucket_failures'
                    : 'sparkline.failures',
                { count: counts.failure },
            ),
        counts.error > 0 &&
            t(
                scope === 'bucket'
                    ? 'sparkline.bucket_errors'
                    : 'sparkline.errors',
                { count: counts.error },
            ),
        counts.warning > 0 &&
            t(
                scope === 'bucket'
                    ? 'sparkline.bucket_warnings'
                    : 'sparkline.warnings',
                { count: counts.warning },
            ),
    ]
        .filter(Boolean)
        .join(' · ');
    const failed = points.some(
        (point) =>
            point.failure_status === 'failed' ||
            (point.failure_count > 0 && point.failure_status == null),
    );
    const interrupted = points.some(
        (point) => point.failure_status === 'interrupted',
    );
    if (!summary && !failed && !interrupted) return undefined;
    const state = failed
        ? failureState
        : counts.error > 0
          ? 'check-error'
          : 'warning';
    const label = t(statusLabels[state]);
    return { state, label: [label, summary].filter(Boolean).join(' · ') };
}

export function useHistorySampleSummary(points: Sample[]) {
    const { t } = useTranslation();
    return historySampleStatus(points, t, 'down', 'range')?.label ?? '';
}
