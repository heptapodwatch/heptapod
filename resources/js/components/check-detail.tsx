import type { ActionNoteDescriptor } from '@/components/action-note-slot';
import { lazy, Suspense, useState, type ReactNode } from 'react';
import { SendToClientSheet } from '@/components/send-to-client-sheet';
import { PageHeaderAction } from '@/components/page-header-actions';
import type { RequestedRun } from '@/hooks/use-requested-run';
import { CheckTabLayout } from '@/components/check-tab-layout';
import { CheckEvidence } from '@/components/check-evidence';
import { DnsComparison } from '@/components/dns-comparison';
import { Skeleton } from '@/components/ui/skeleton';
import { ApplicationHealthDetail } from '@/components/application-health-detail';
import { ChartAreaInteractive } from '@/components/chart-area-interactive';
import { lazyChart } from '@/components/lazy-chart';
import { MonthlyUptime } from '@/components/monthly-uptime';
import { PerformanceEvidence } from '@/components/performance-evidence';
import { useCheckHeadline } from '@/hooks/use-check-headline';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { useTranslation } from 'react-i18next';
import {
    findings as findingsExport,
    update as checkUpdate,
} from '@/routes/sites/checks';

// Only a cron check shows its tasks, so their code loads with that check rather than with every site page.
const CronTasksDetail = lazy(() =>
    import('@/components/cron-tasks-detail').then((module) => ({
        default: module.CronTasksDetail,
    })),
);
// Lighthouse's timings and charts load with a check page, not with every site page.
const LighthouseDetail = lazyChart(
    () =>
        import('@/components/lighthouse-detail').then(
            (module) => module.LighthouseDetail,
        ),
    'lighthouse',
);
const MailDeliveryDetail = lazy(() =>
    import('@/components/mail-delivery-detail').then((module) => ({
        default: module.MailDeliveryDetail,
    })),
);

export function CheckDetail({
    page,
    primaryAction,
    actionNote,
    runStatus,
    incident,
    requestedRun,
}: {
    page: Heptapod.Data.Ui.CheckTabPageData;
    primaryAction?: ReactNode;
    actionNote?: ActionNoteDescriptor;
    /** A run in flight (status row, late note) and the run history's pending changes, below the header. */
    runStatus?: ReactNode;
    /** The incident block (open, or the one in `?incident=`), below the evidence. */
    incident?: ReactNode;
    requestedRun: RequestedRun;
}) {
    const headlineFor = useCheckHeadline();
    const { auth } = usePage().props;
    const { t } = useTranslation();
    const { check } = page;
    const [sendOpen, setSendOpen] = useState(false);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [savingFinding, setSavingFinding] = useState(false);
    const editFinding = (url: string, ignore: boolean) => {
        setSavingFinding(true);
        router.patch(
            checkUpdate.url({ site: page.header.id, check: check.id }),
            { ignore_finding: { url, ignore } },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success(
                        t(
                            ignore
                                ? 'crawl.ignore.saved'
                                : 'crawl.ignore.restored',
                        ),
                        { description: t('crawl.ignore.next_evaluation') },
                    );
                },
                onError: () => {
                    toast.error(t('crawl.ignore.error'));
                },
                onFinish: () => setSavingFinding(false),
            },
        );
    };
    // Findings a client's editor can act on: broken links, insecure content, sitemap addresses that fail.
    const sendable =
        auth.canManageChannels &&
        page.client !== null &&
        !page.client.is_internal &&
        ['broken_links', 'mixed_content', 'sitemap'].includes(check.key) &&
        (check.state === 'failed' || check.state === 'warning') &&
        page.runs.length > 0;
    const latest = page.runs[0];
    const headline = headlineFor(check);
    const evidence = (
        <>
            {check.key === 'performance' ? (
                <PerformanceEvidence page={page} />
            ) : page.history?.check_type === 'dns' ? (
                <DnsComparison
                    page={page}
                    history={page.history}
                    requestedRun={requestedRun}
                />
            ) : page.history?.check_type === 'cron' ? (
                <Suspense fallback={<Skeleton className="h-64 w-full" />}>
                    <CronTasksDetail page={page} history={page.history} />
                </Suspense>
            ) : page.history?.check_type === 'mail_delivery' ? (
                <Suspense fallback={<Skeleton className="h-48 w-full" />}>
                    <MailDeliveryDetail page={page} history={page.history} />
                </Suspense>
            ) : page.history?.check_type === 'application_health' ? (
                <ApplicationHealthDetail history={page.history} />
            ) : (
                <>
                    {page.response_time && (
                        <ChartAreaInteractive
                            series={page.response_time}
                            phases={page.phase_series}
                        />
                    )}
                    {page.monthly_uptime && (
                        <MonthlyUptime data={page.monthly_uptime} />
                    )}
                    <CheckEvidence
                        action={
                            sendable ? (
                                <PageHeaderAction
                                    type="button"
                                    variant="outline"
                                    onClick={() => setSendOpen(true)}
                                >
                                    {t('client_messages.send_action')}
                                </PageHeaderAction>
                            ) : undefined
                        }
                        findingActions={
                            check.key === 'broken_links'
                                ? {
                                      openSettings: () => setSettingsOpen(true),
                                      edit: page.check_settings.can_update
                                          ? editFinding
                                          : undefined,
                                      saving: savingFinding,
                                  }
                                : undefined
                        }
                        type={check.key}
                        detail={page.detail}
                        history={page.history}
                        presentation={check.presentation}
                        latest={latest}
                        since={check.open_incident_started_at}
                        headerTime={check.checked_at}
                        exportContext={
                            [
                                'broken_links',
                                'mixed_content',
                                'sitemap',
                            ].includes(check.key)
                                ? {
                                      url: (format, query) =>
                                          findingsExport.url(
                                              {
                                                  site: page.header.id,
                                                  check: check.id,
                                                  format,
                                              },
                                              { query },
                                          ),
                                  }
                                : undefined
                        }
                        origin={new URL(page.header.url).origin}
                        requestedHost={new URL(page.header.url).hostname}
                    />
                    {(page.history?.check_type === 'lighthouse' ||
                        page.daily_metric_history) && (
                        <Suspense
                            fallback={<Skeleton className="h-64 w-full" />}
                        >
                            <LighthouseDetail page={page} />
                        </Suspense>
                    )}
                </>
            )}
        </>
    );
    return (
        <>
            <CheckTabLayout
                page={page}
                headline={headline}
                primaryAction={primaryAction}
                actionNote={actionNote}
                runStatus={runStatus}
                evidence={evidence}
                incident={incident}
                settingsVisibility={{
                    open: settingsOpen,
                    setOpen: setSettingsOpen,
                }}
            />
            {sendable && page.client && sendOpen && (
                <SendToClientSheet
                    open
                    onOpenChange={setSendOpen}
                    client={page.client}
                    subject={{ kind: 'findings', check_id: check.id }}
                    initialDesign={page.mail_design}
                />
            )}
        </>
    );
}
