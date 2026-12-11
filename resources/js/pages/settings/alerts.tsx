import type { ComponentProps } from 'react';
import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { TeamAlertSensitivity } from '@/components/alert-sensitivity-form';
import { FormSection } from '@/components/form-section';
import { PageHeader } from '@/components/page-header';
import 'virtual:page-catalog/settings';

export default function Alerts(
    props: Omit<ComponentProps<typeof TeamAlertSensitivity>, 'canChange'>,
) {
    const { t } = useTranslation();
    return (
        <>
            <Head title={t('alert_sensitivity.title')} />
            <PageHeader
                title={t('alert_sensitivity.title')}
                description={t('alert_sensitivity.page_description')}
            />
            <FormSection
                title={t('alert_sensitivity.title')}
                description={t('alert_sensitivity.intro')}
                detail={t('alert_sensitivity.intro_detail')}
            >
                <TeamAlertSensitivity {...props} canChange />
            </FormSection>
        </>
    );
}
