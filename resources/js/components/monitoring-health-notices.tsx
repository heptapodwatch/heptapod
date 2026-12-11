import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { TextLink } from '@/components/text-link';
import { Alert, AlertTitle } from '@/components/ui/alert';

/**
 * The shared monitoring-health causes (dispatcher, system issues, unavailable or late checks) as PageHeader notices:
 * one line each with the server-chosen action. A page that lists some of them itself (Status lists the open system
 * issues) names those titles in `except`, so each cause shows once.
 */
export function MonitoringHealthNotices({
    except = [],
}: {
    except?: string[];
}) {
    const { t } = useTranslation();
    const causes = (usePage().props.overallHealth?.causes ?? []).filter(
        (cause) => !except.includes(cause.title_key),
    );
    return causes.map((cause) => (
        <Alert
            key={cause.title_key}
            tone="warning"
            action={
                <TextLink document href={cause.href}>
                    {t(cause.action_key)}
                </TextLink>
            }
        >
            <AlertTitle>{t(cause.title_key)}</AlertTitle>
        </Alert>
    ));
}
