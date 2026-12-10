import { usePage } from '@inertiajs/react';
import { Settings } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import { Rail } from '@/components/rail';
import { SectionTabs } from '@/components/section-tabs';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { activeNavigationEntry, visibleNavigation } from '@/lib/navigation';

/** Every /system page: the System rail (System health, Runs, Updates & backups, Settings last); System › Settings has its pages as tabs. */
export default function SystemLayout({ children }: PropsWithChildren) {
    const { t } = useTranslation();
    const { currentUrl } = useCurrentUrl();
    const { auth } = usePage().props;
    const visible = visibleNavigation(auth);
    const pages = visible.filter((entry) => entry.group === 'System');
    const settingsPages = visible.filter(
        (entry) => entry.group === 'SystemSettings',
    );
    const activeSetting = activeNavigationEntry(settingsPages, currentUrl);
    // System health owns the /system prefix, so it would also claim the settings pages.
    const activePage = activeSetting
        ? undefined
        : activeNavigationEntry(pages, currentUrl);

    return (
        <Rail
            label={t('System')}
            groups={[
                {
                    key: 'system',
                    entries: pages.map((entry) => ({
                        key: entry.href,
                        href: entry.href,
                        label: t(entry.title),
                        mark: <entry.icon aria-hidden />,
                        active: entry === activePage,
                    })),
                },
            ]}
            settings={
                settingsPages[0] && {
                    key: 'settings',
                    href: settingsPages[0].href,
                    label: t('Settings'),
                    mark: <Settings aria-hidden />,
                    active: activeSetting !== undefined,
                }
            }
        >
            {activeSetting && (
                <SectionTabs
                    label={t('Settings')}
                    value={activeSetting.href}
                    items={settingsPages.map((entry) => ({
                        value: entry.href,
                        href: entry.href,
                        label: t(entry.title),
                    }))}
                />
            )}
            {children}
        </Rail>
    );
}
