import { usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import { Rail } from '@/components/rail';
import { useCurrentUrl } from '@/hooks/use-current-url';
import {
    activeNavigationEntry,
    settingsGroups,
    visibleNavigation,
} from '@/lib/navigation';

const groupLabels: Record<(typeof settingsGroups)[number], string> = {
    You: 'settings.group.you',
    Alerts: 'settings.group.alerts',
    Team: 'Team',
    Instance: 'Instance',
};

/** Every /settings page: the Settings rail (You, Alerts, Team, Instance); tabs below lg. */
export default function SettingsLayout({ children }: PropsWithChildren) {
    const { t } = useTranslation();
    const { currentUrl } = useCurrentUrl();
    const { auth } = usePage().props;
    const items = visibleNavigation(auth).filter((entry) =>
        (settingsGroups as readonly string[]).includes(entry.group),
    );
    const activeItem = activeNavigationEntry(items, currentUrl);

    return (
        <Rail
            label={t('Settings')}
            phone="tabs"
            groups={settingsGroups.map((group) => ({
                key: group,
                label: t(groupLabels[group]),
                entries: items
                    .filter((entry) => entry.group === group)
                    .map((entry) => ({
                        key: entry.href,
                        href: entry.href,
                        label: t(entry.title),
                        mark: <entry.icon aria-hidden />,
                        active: entry === activeItem,
                    })),
            }))}
        >
            {children}
        </Rail>
    );
}
