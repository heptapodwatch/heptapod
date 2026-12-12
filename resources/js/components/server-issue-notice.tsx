import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useFormat } from '@/hooks/use-format';

type ServerIssue = Heptapod.Addons.Servers.Data.ServerIssueData;

/**
 * One open issue as a page notice: what is wrong, its threshold and since when; past issues are in Incidents. While
 * the server is snoozed the notice says the alerts wait (the issue stays visible).
 */
export function ServerIssueNotice({
    issue,
    snoozedUntil,
}: {
    issue: ServerIssue;
    snoozedUntil: string | null;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const value = (key: string) => Number(issue.values[key]);
    const percent = (key: string) =>
        format.number(value(key) / 100, {
            style: 'percent',
            maximumFractionDigits: 0,
        });
    const minutes = format.number(value('minutes'));
    const detail =
        issue.kind === 'no_report'
            ? t('servers.issue_notice.no_report', { minutes })
            : issue.kind === 'load_high'
              ? t('servers.issue_notice.load_high', {
                    threshold: format.number(value('threshold'), {
                        minimumFractionDigits: 1,
                        maximumFractionDigits: 2,
                    }),
                    minutes,
                })
              : t('servers.issue_notice.limit', {
                    threshold: percent('threshold'),
                    minutes,
                });
    return (
        <Alert tone={issue.kind === 'no_report' ? 'warning' : 'danger'}>
            <AlertTitle>
                {t(`servers.issue.${issue.kind}`)}
                {issue.scope !== '' && (
                    <span className="font-mono"> {issue.scope}</span>
                )}
            </AlertTitle>
            <AlertDescription>
                {detail} {t('servers.issue_notice.since')}{' '}
                <AbsoluteTime value={issue.opened_at} />.
                {snoozedUntil !== null && (
                    <>
                        {' '}
                        {t('servers.issue_notice.snoozed')}{' '}
                        <AbsoluteTime value={snoozedUntil} />.
                    </>
                )}
            </AlertDescription>
        </Alert>
    );
}
