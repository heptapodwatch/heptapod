import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { PageHeader } from '@/components/page-header';
import type { SettingsPage } from '@/components/recipient-settings/model';
import { RecipientSettings } from '@/components/recipient-settings/recipient-settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { ClientSettingsLayout } from '@/layouts/client-settings-layout';

/** One client's channels: where it can be reached, and what it hears without a manual send (design §7.1). */
export default function ClientNotifications({
    settings,
    client,
}: {
    settings: SettingsPage;
    client: Heptapod.Data.Ui.ClientData;
}) {
    const { t } = useTranslation();
    return (
        <>
            <Head title={`${client.name} · ${t('Notifications')}`} />
            <ClientSettingsLayout client={client} current="notifications">
                <PageHeader
                    title={t('Notifications')}
                    description={t('recipient_settings.client.description')}
                />
                <RecipientSettings
                    page={settings}
                    pageProp="settings"
                    title={t('recipient_settings.channels.title')}
                    scopeDescription={t('recipient_settings.client.scope', {
                        count: settings.site_count,
                    })}
                    notice={
                        <Alert tone="info">
                            <AlertTitle>
                                {t('recipient_settings.client.notice_title')}
                            </AlertTitle>
                            <AlertDescription>
                                {t('recipient_settings.client.notice_body')}
                            </AlertDescription>
                        </Alert>
                    }
                />
            </ClientSettingsLayout>
        </>
    );
}
