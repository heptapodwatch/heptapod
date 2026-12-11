import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import { ClientMark } from '@/components/client-mark';
import { EntityLink } from '@/components/entity-link';
import { Rail } from '@/components/rail';
import {
    notifications as clientNotifications,
    settings as clientSettings,
    show as clientShow,
} from '@/routes/clients';

/**
 * A client's settings area (Settings, Notifications; "No client" has only Settings). Like a site, the client is the rail's first row: avatar and
 * name, and the whole row leads back to the client's page. In a narrow content area the row sits above the two pages as tabs.
 */
export function ClientSettingsLayout({
    client,
    current,
    children,
}: PropsWithChildren<{
    client: Heptapod.Data.Ui.ClientData;
    current: 'settings' | 'notifications';
}>) {
    const { t } = useTranslation();
    const mark = <ClientMark client={client} small />;
    return (
        <Rail
            label={t('Client settings')}
            phone="tabs"
            head={{
                entry: {
                    key: 'client',
                    href: clientShow.url(client.id),
                    label: client.name,
                    mark,
                    active: false,
                },
            }}
            phoneHead={
                <EntityLink
                    name={client.name}
                    icon={mark}
                    href={clientShow.url(client.id)}
                />
            }
            groups={[
                {
                    key: 'settings',
                    entries: [
                        {
                            key: 'settings',
                            href: clientSettings.url(client.id),
                            // The entry, the button that opens it and the page title share one label.
                            label: t('Client settings'),
                            active: current === 'settings',
                        },
                        // "No client" has no customer to notify.
                        ...(client.is_internal
                            ? []
                            : [
                                  {
                                      key: 'notifications',
                                      href: clientNotifications.url(client.id),
                                      label: t('Notifications'),
                                      active: current === 'notifications',
                                  },
                              ]),
                    ],
                },
            ]}
        >
            {children}
        </Rail>
    );
}
