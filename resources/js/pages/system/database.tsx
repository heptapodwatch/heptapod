import 'virtual:page-catalog/settings';
import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { DatabaseGrowth } from '@/components/database-growth';
import { PageHeader } from '@/components/page-header';

/** System → Database: how large the database is and where it is heading with the enforced retention. */
export default function SystemDatabase({
    growth,
}: Heptapod.Data.Ui.SystemDatabasePageData) {
    const { t } = useTranslation();
    return (
        <>
            <Head title={t('system.database.title')} />
            <PageHeader
                title={t('system.database.title')}
                description={t('pages.database.description')}
            />
            <DatabaseGrowth growth={growth} />
        </>
    );
}
