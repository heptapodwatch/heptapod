import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';

/** Marks a page of an experimental instance feature; renders nothing while that feature is off (shared `features`). */
export function ExperimentalBadge({
    feature,
}: {
    feature: Heptapod.Contracts.InstanceFeature;
}) {
    const { t } = useTranslation();
    const { features } = usePage().props;

    return features.includes(feature) ? (
        <Badge variant="outline">{t('features.experimental')}</Badge>
    ) : null;
}
