import { Settings } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from '@/components/link';
import { Button } from '@/components/ui/button';
import { ClientMark } from '@/components/client-mark';
import { PageHeader } from '@/components/page-header';
import { settings as clientSettings } from '@/routes/clients';

/** The client page's header: who it is, and for people who manage it the way into its settings. */
export function ClientHeader({
    client,
    canManage,
}: {
    client: Heptapod.Data.Ui.ClientData;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    return (
        <>
            <PageHeader
                title={client.name}
                description={t(
                    client.is_internal
                        ? 'pages.client.internal_header_description'
                        : 'pages.client.header_description',
                )}
                leading={<ClientMark client={client} />}
                actions={
                    canManage && (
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
        </>
    );
}
