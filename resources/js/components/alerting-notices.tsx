import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { TextLink } from '@/components/text-link';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useFormat } from '@/hooks/use-format';
import { index as sitesIndex } from '@/routes/sites';
import {
    edit as ownNotifications,
    team as teamNotifications,
} from '@/routes/settings/notifications';

/**
 * What keeps Heptapod from checking, or from telling anyone: the dispatcher stopped, no alert route, nothing checked,
 * channels that need attention. Each shows only while it is true.
 */
export function AlertingNotices() {
    const { t } = useTranslation();
    const format = useFormat();
    const {
        overallHealth: health,
        notificationAttention: channels,
        auth,
    } = usePage().props;
    if (!health) return null;
    // The states on the page may be old: say so first, and leave the route warning to a moment the states can be trusted.
    const stale = health.status === 'down' && health.active_checks > 0;
    return (
        <>
            {stale && (
                <Alert tone="danger">
                    <AlertTitle>{t('Monitoring is not current.')}</AlertTitle>
                    <AlertDescription>
                        {t('Last dispatcher heartbeat: {{time}}.', {
                            time: health.dispatcher_at
                                ? format.relative(health.dispatcher_at)
                                : '—',
                        })}
                    </AlertDescription>
                </Alert>
            )}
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
