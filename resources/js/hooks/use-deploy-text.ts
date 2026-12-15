import { useTranslation } from 'react-i18next';
import { useFormat } from '@/hooks/use-format';

type Deploy = Heptapod.Contracts.DeployMarkerData;

/** "Deploy a1b2c3", or "Deploy" without a ref; the ref is untrusted text and renders as text. */
export function useDeployTitle() {
    const { t } = useTranslation();
    return (deploy: Deploy) =>
        deploy.ref
            ? t('deploys.marker', { ref: deploy.ref })
            : t('deploys.marker_unnamed');
}

/**
 * The outcome ("Failed", "Not finished"; a start-only deploy has none), "Took 2m" or "Ended about 10:04, from checks",
 * then the message: what a deploy's title does not say. A start-only deploy whose end is unknown names no end. Without
 * the chart library, so the incident timeline does not load it.
 */
export function useDeployFacts() {
    const { t } = useTranslation();
    const format = useFormat();
    return (deploy: Deploy) =>
        [
            deploy.status && t(`deploys.status.${deploy.status}`),
            deploy.finished_at &&
                (deploy.end_source === 'heuristic'
                    ? t('deploys.ended_from_checks', {
                          time: format.time(deploy.finished_at),
                      })
                    : t('deploys.duration', {
                          // A clock that stepped back never shows a negative duration.
                          duration: format.duration(
                              Math.max(
                                  0,
                                  (Date.parse(deploy.finished_at) -
                                      Date.parse(deploy.started_at)) /
                                      1000,
                              ),
                          ),
                      })),
            deploy.message,
        ]
            .filter(Boolean)
            .join(' · ');
}
