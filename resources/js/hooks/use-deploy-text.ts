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
 * "Took 2m" or "Not finished", then the message: what a deploy's title does not say. Without the chart library, so the
 * incident timeline does not load it.
 */
export function useDeployFacts() {
    const { t } = useTranslation();
    const format = useFormat();
    return (deploy: Deploy) =>
        [
            deploy.finished_at
                ? t('deploys.duration', {
                      // A clock that stepped back never shows a negative duration.
                      duration: format.duration(
                          Math.max(
                              0,
                              (Date.parse(deploy.finished_at) -
                                  Date.parse(deploy.started_at)) /
                                  1000,
                          ),
                      ),
                  })
                : t('deploys.not_finished'),
            deploy.message,
        ]
            .filter(Boolean)
            .join(' · ');
}
