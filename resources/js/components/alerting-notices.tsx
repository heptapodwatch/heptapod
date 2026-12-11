import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { TextLink } from '@/components/text-link';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { index as sitesIndex } from '@/routes/sites';
import {
    edit as ownNotifications,
    team as teamNotifications,
} from '@/routes/settings/notifications';

/**
 * What keeps Heptapod from telling anyone, or from checking at all: no alert route, nothing checked, channels that
 * need attention. Each shows only while it is true. That the dispatcher stopped is a monitoring-health cause
 * (MonitoringHealthNotices); while it lasts, the states may be old and the route warning waits.
 */
export function AlertingNotices() {
    const { t } = useTranslation();
    const {
        overallHealth: health,
        notificationAttention: channels,
        auth,
    } = usePage().props;
    if (!health) return null;
    const stale = health.status === 'down' && health.active_checks > 0;
    return (
        <>
            {!stale &&
                health.active_checks > 0 &&
                !health.notifications_covered && (
                    <Alert
                        tone="danger"
                        action={
                            auth.canManageChannels ? (
                                <TextLink href={teamNotifications.url()}>
                                    {t('add_site.no_rules.action')}
                                </TextLink>
                            ) : undefined
                        }
                    >
                        <AlertTitle>
                            {t('No monitored check has an alert route.')}
                        </AlertTitle>
                        <AlertDescription>
                            {t(
                                'A failure sends no alert until a channel hears about outages or failures.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}
            {health.site_count > 0 && health.active_checks === 0 && (
                <Alert
                    tone="warning"
                    action={
                        <TextLink
                            href={sitesIndex.url({
                                query: { 'filter[state]': 'paused' },
                            })}
                        >
                            {t('Pick sites')}
                        </TextLink>
                    }
                >
                    <AlertTitle>
                        {t('Paused is not the same as fine.')}
                    </AlertTitle>
                    <AlertDescription>
                        {t('Select paused sites to resume monitoring.')}
                    </AlertDescription>
                </Alert>
            )}
            {channels.length > 0 && (
                <Alert
                    tone="warning"
                    action={
                        <TextLink
                            href={
                                auth.canManageChannels
                                    ? teamNotifications.url()
                                    : ownNotifications.url()
                            }
                        >
                            {t('Notifications')}
                        </TextLink>
                    }
                >
                    <AlertTitle>{t('Channels need attention')}</AlertTitle>
                    <AlertDescription>
                        {channels
                            .map((item) => `${item.label}: ${item.reason}`)
                            .join(' · ')}
                    </AlertDescription>
                </Alert>
            )}
        </>
    );
}
