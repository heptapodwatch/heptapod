import { usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import { Rail } from '@/components/rail';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { activeNavigationEntry, visibleNavigation } from '@/lib/navigation';

/** Every /system page: the System rail (System health, Runs, Updates & backups); tabs below lg. */
export default function SystemLayout({ children }: PropsWithChildren) {
    const { t } = useTranslation();
    const { currentUrl } = useCurrentUrl();
    const { auth } = usePage().props;
    const pages = visibleNavigation(auth).filter(
        (entry) => entry.group === 'System',
    );
    const activePage = activeNavigationEntry(pages, currentUrl);

    return (
        <Rail
            label={t('System')}
            phone="tabs"
            groups={[
                {
                    key: 'system',
                    label: t('System'),
                    entries: pages.map((entry) => ({
                        key: entry.href,
                        href: entry.href,
                        label: t(entry.title),
                        mark: <entry.icon aria-hidden />,
                        active: entry === activePage,
                    })),
                },
            ]}
        >
            {children}
        </Rail>
    );
}
