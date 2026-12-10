import { Settings } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from '@/components/link';
import { Button } from '@/components/ui/button';
import { ClientMark } from '@/components/client-mark';
import { PageHeader } from '@/components/page-header';
import { SectionTabs } from '@/components/section-tabs';
import {
    notifications as clientNotifications,
    settings as clientSettings,
    show as clientShow,
} from '@/routes/clients';

export type ClientSection =
    | 'sites'
    | 'incidents'
    | 'messages'
    | 'notifications'
    | 'settings';

export function ClientHeader({
    client,
    section,
    canManage,
}: {
    client: Heptapod.Data.Ui.ClientData;
    section: ClientSection;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const onClient = section !== 'settings' && section !== 'notifications';
    return (
        <>
            <PageHeader
                title={client.name}
                description={t('pages.client.header_description')}
                leading={<ClientMark client={client} />}
                actions={
                    canManage &&
                    onClient && (
                        <Button variant="outline" asChild>
                            <Link href={clientSettings.url(client.id)}>
                                <Settings aria-hidden />
                                {t('Client settings')}
                            </Link>
                        </Button>
                    )
                }
                meta={
                    client.archived_at ? (
                        <span>
                            {t(
                                'This client is archived. Monitoring is paused.',
                            )}
                        </span>
                    ) : undefined
                }
            />
            {/* The client page is one page. Its settings area has two pages; the client's name leads back from them. */}
            {!onClient && (
                <SectionTabs
                    label={t('Client settings')}
                    value={section}
                    items={[
                        {
                            value: 'client',
                            label: client.name,
                            href: clientShow.url(client.id),
                        },
                        {
                            value: 'settings',
                            label: t('Settings'),
                            href: clientSettings.url(client.id),
                        },
                        {
                            value: 'notifications',
                            label: t('Notifications'),
                            href: clientNotifications.url(client.id),
                        },
                    ]}
                />
            )}
        </>
    );
}
