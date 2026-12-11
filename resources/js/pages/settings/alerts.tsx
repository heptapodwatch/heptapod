import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';
import { TeamAlertSensitivity } from '@/components/alert-sensitivity-form';
import { FormSection } from '@/components/form-section';
import { MailConfigurationNotice } from '@/components/mail-configuration-notice';
import { PageHeader } from '@/components/page-header';
import { RecipientSettings } from '@/components/recipient-settings/recipient-settings';
import { TextLink } from '@/components/text-link';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Disclosure } from '@/components/ui/disclosure';
import { httpErrorMessage, useHttpRequest } from '@/hooks/use-http-request';
import { index as clientsIndex } from '@/routes/clients';
import { dismiss as dismissMigrationReport } from '@/routes/settings/notifications/team/migration-report';
import 'virtual:page-catalog/settings';

/** The report the 2026-10-30 conversion stored once; the Owner hides it for everyone. */
function MigrationReport({ report }: { report: string[] }) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const [dismissed, setDismissed] = useState(false);
    const dismissal = useHttpRequest();
    if (dismissed || report.length === 0) return null;
    const dismiss = async () => {
        try {
            await dismissal.delete(dismissMigrationReport.url());
            setDismissed(true);
        } catch (error: unknown) {
            toast.error(
                httpErrorMessage(
                    error,
                    t,
                    'recipient_settings.migration.dismiss_failed',
                ),
            );
        }
    };
    return (
        <Alert
            tone="info"
            action={
                auth.canManageInstance ? (
                    <Button
                        variant="outline"
                        disabled={dismissal.processing}
                        onClick={() => void dismiss()}
                    >
                        {t('recipient_settings.migration.dismiss')}
                    </Button>
                ) : undefined
            }
        >
            <AlertTitle>{t('recipient_settings.migration.title')}</AlertTitle>
            <AlertDescription>
                <Disclosure
                    summary={t('recipient_settings.migration.summary', {
                        count: report.length,
                    })}
                >
                    <ul className="mt-2 list-disc space-y-1 pl-5">
                        {report.map((line) => (
                            <li key={line}>{line}</li>
                        ))}
                    </ul>
                </Disclosure>
            </AlertDescription>
        </Alert>
    );
}

/**
 * Settings › Alerts: who hears about problems, where, and how soon. Team channels only for those who manage them (the
 * server sends `team` as null otherwise), then the viewer's own channels, then the team's alert sensitivity.
 */
export default function Alerts({
    own,
    team,
    sensitivity,
}: Heptapod.Data.Ui.AlertsSettingsPageData) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    return (
        <>
            <Head title={t('Alerts')} />
            <PageHeader
                title={t('Alerts')}
                description={t('alerts.description')}
                notices={
                    <>
                        <MailConfigurationNotice />
                        {team?.migration_report && (
                            <MigrationReport report={team.migration_report} />
                        )}
                    </>
                }
            />
            {team && (
                <div id="team" className="scroll-mt-4">
                    <RecipientSettings
                        page={team}
                        pageProp="team"
                        title={t('alerts.team_channels')}
                        scopeDescription={t('recipient_settings.team.scope', {
                            count: team.site_count,
                        })}
                        footnote={
                            <p className="text-sm text-muted-foreground">
                                {t('alerts.client_channels')}{' '}
                                <TextLink href={clientsIndex.url()}>
                                    {t('Clients')}
                                </TextLink>
                            </p>
                        }
                    />
                </div>
            )}
            <div id="you" className="scroll-mt-4">
                <RecipientSettings
                    page={own}
                    pageProp="own"
                    title={t('alerts.your_channels')}
                    scopeDescription={t('recipient_settings.me.scope', {
                        count: own.site_count,
                    })}
                    shortcutCreate={team === null}
                />
            </div>
            <div id="sensitivity" className="scroll-mt-4">
                <FormSection
                    title={t('alert_sensitivity.title')}
                    description={t('alert_sensitivity.intro')}
                    detail={t('alert_sensitivity.intro_detail')}
                >
                    <TeamAlertSensitivity
                        {...sensitivity}
                        canChange={auth.canManageChannels}
                    />
                </FormSection>
            </div>
        </>
    );
}
