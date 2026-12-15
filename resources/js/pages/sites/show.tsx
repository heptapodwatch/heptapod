import {
    hasActionNote,
    type ActionNoteDescriptor,
} from '@/components/action-note-slot';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { isCoalescedStateChange, useLiveReload } from '@/hooks/use-live';
import { useBufferedChanges } from '@/hooks/use-buffered-changes';
import { useRequestedRun } from '@/hooks/use-requested-run';
import { PendingChanges } from '@/components/pending-changes';
import { useEffect, useId, useState } from 'react';
import { SiteOverviewHeader } from '@/components/site-header';
import { SiteRunningStrip } from '@/components/site-running-strip';
import { Button } from '@/components/ui/button';
import { useTranslation } from 'react-i18next';
import { IncidentsCard } from '@/components/incidents-card';
import { SiteAttention } from '@/components/site-attention';
import {
    CheckRunStatusRow,
    RunCheckReason,
    useCheckRun,
} from '@/components/check-run-status';
import { CheckDetail } from '@/components/check-detail';
import { IncidentBlock } from '@/components/incident-block';
import { SiteOverviewContent } from '@/components/site-overview-content';
import { SiteSectionsLayout } from '@/layouts/site-sections-layout';
import { useFormat } from '@/hooks/use-format';
import { index as sitesIndex, settings as siteSettings } from '@/routes/sites';
import {
    run as checkRun,
    cancel as cancelRun,
    enable as checkEnable,
} from '@/routes/sites/checks';
import { preloadCharts, type ChartName } from '@/components/lazy-chart';

type SitePage =
    | Heptapod.Data.Ui.SiteOverviewPageData
    | Heptapod.Data.Ui.CheckTabPageData;

const noRuns: Heptapod.Data.Ui.CheckRunData[] = [];

/** The plots a check tab shows on open (the evidence branches of CheckDetail), loaded with its data (app.tsx). */
export function preload(page: SitePage): Promise<void> {
    if (!('check' in page)) return Promise.resolve();
    if (page.check.key === 'performance') return preloadCharts(['performance']);
    const type = page.history?.check_type;
    if (
        ['dns', 'cron', 'mail_delivery', 'application_health'].includes(
            type ?? '',
        )
    )
        return Promise.resolve();
    const charts: ChartName[] = [];
    if (page.response_time) charts.push('response-time');
    if (page.monthly_uptime) charts.push('monthly-uptime');
    if (type === 'lighthouse' || page.daily_metric_history)
        charts.push('lighthouse');
    return preloadCharts(charts);
}

export default function SiteShow(page: SitePage) {
    const { t } = useTranslation();
    const format = useFormat();
    const isCheck = 'check' in page;
    const [pending, setPending] = useState(false);
    const [cancelPending, setCancelPending] = useState(false);
    const [enablePending, setEnablePending] = useState(false);
    const run = isCheck ? page.schedule.run : null;
    const activeRun = useCheckRun(isCheck ? page.check.id : 0, run);
    useLiveReload(
        ['state.changed'],
        isCheck
            ? [
                  'site',
                  'header',
                  'client',
                  'maintenance',
                  'incidents',
                  'check',
                  'schedule',
                  'runs',
                  'metrics',
                  'phase_series',
                  'detail',
                  'history',
                  'response_time',
                  'monthly_uptime',
                  'response_p95_hourly',
                  'performance_noise',
                  'performance_slow_responses',
                  // A deletion request takes these actions away together with the badge.
                  'can_run',
                  'can_move',
                  'check_settings',
                  'incident_block',
              ]
            : [
                  'site',
                  'header',
                  'client',
                  'maintenance',
                  'incidents',
                  'history',
                  'uptime_ranges',
                  'response_ms',
                  'lighthouse',
                  'resume_at',
                  'repositories',
                  'can_manage',
                  'can_move',
                  'last_deploy',
              ],
        (signal) =>
            signal.ids.site === page.header.id ||
            signal.ids.client === page.header.client_id ||
            isCoalescedStateChange(signal),
        true,
        {
            missingResource: {
                url: sitesIndex.url(),
                message: t('Site deleted'),
            },
        },
    );
    const requestedRun = useRequestedRun(
        page.site.id,
        isCheck ? page.check.id : null,
    );
    const finishedRun = requestedRun.finished;
    // The own run is applied once the live reload after its completion brought its row.
    const ownRun =
        finishedRun &&
        (finishedRun.checkRunId === null ||
            (isCheck &&
                page.runs.some((run) => run.id === finishedRun.checkRunId)))
            ? finishedRun
            : null;
    const bufferedRuns = useBufferedChanges(
        isCheck ? page.runs : noRuns,
        (run) => run.id,
        undefined,
        undefined,
        undefined,
        ownRun && {
            token: ownRun.attemptId,
            accepts: (run) => run.id === ownRun.checkRunId,
        },
    );
    useEffect(() => {
        if (ownRun) requestedRun.consume();
    }, [ownRun]);
    const incidentBlock = isCheck ? page.incident_block : null;
    const blockIncidentId = incidentBlock?.incident.id ?? null;
    // Opened for one incident (`?incident=`, a mail link): the block takes focus and names the page.
    const [openedForIncident] = useState(() =>
        new URLSearchParams(window.location.search).has('incident'),
    );
    useEffect(() => {
        if (blockIncidentId === null) return;
        const url = new URL(window.location.href);
        if (url.searchParams.has('incident')) return;
        // The open incident shown here stays when it resolves: live reloads ask for it by number.
        url.searchParams.set('incident', String(blockIncidentId));
        router.replace({
            url: url.pathname + url.search + url.hash,
            preserveScroll: true,
            preserveState: true,
            preserveFlash: true,
        });
    }, [blockIncidentId]);
    const { site, client, header } = page;
    const listedChecks = site.checks.filter(
        (check) => check.enabled || (isCheck && check.id === page.check.id),
    );
    const canManage = isCheck ? page.can_run : page.can_manage;
    const runNoteId = useId();
    // Mail delivery is passive: there is nothing to run, only Turn on while it is off.
    const canShowRunAction =
        isCheck &&
        page.can_run &&
        (!page.check.enabled || header.state !== 'paused') &&
        !(page.check.enabled && page.check.key === 'mail_delivery');
    const canProduceRunNote =
        isCheck &&
        canShowRunAction &&
        (!page.check.enabled || page.check.unavailable_reason === null);
    const runStandingNote =
        isCheck && page.check.enabled && activeRun ? (
            <RunCheckReason run={activeRun} />
        ) : null;
    const runActionNote: ActionNoteDescriptor | undefined = canProduceRunNote
        ? {
              id: runNoteId,
              content: runStandingNote,
          }
        : undefined;
    const runAction = canShowRunAction ? (
        <Button
            variant="default"
            aria-describedby={
                hasActionNote(runActionNote) ? runNoteId : undefined
            }
            disabled={
                pending ||
                enablePending ||
                (page.check.enabled && activeRun !== null) ||
                (page.check.enabled && page.check.unavailable_reason !== null)
            }
            onClick={() => {
                if (page.check.enabled) {
                    setPending(true);
                    requestedRun.request();
                } else setEnablePending(true);
                router.post(
                    (page.check.enabled ? checkRun : checkEnable).url({
                        site: site.id,
                        check: page.check.id,
                    }),
                    // A run started beside an incident returns to it.
                    page.check.enabled && blockIncidentId !== null
                        ? { incident: blockIncidentId }
                        : {},
                    {
                        preserveScroll: true,
                        onSuccess: (response) => {
                            if (page.check.enabled) {
                                requestedRun.accept(response);
                            }
                        },
                        onError: (errors) => {
                            requestedRun.abandon();
                            const messages = Object.entries(errors)
                                .filter(([key]) => key !== '_refusal')
                                .map(([, message]) => message);
                            // `_refusal` already flashed a toast from the server.
                            if (messages.length > 0) {
                                toast.error(messages.join(' · '));
                            }
                        },
                        onHttpException: () => {
                            requestedRun.abandon();
                        },
                        onFinish: () => {
                            setPending(false);
                            setEnablePending(false);
                        },
                    },
                );
            }}
        >
            {t(
                page.check.enabled
                    ? pending
                        ? 'Running check…'
                        : 'Run check'
                    : enablePending
                      ? 'Turning on…'
                      : 'Turn on',
            )}
        </Button>
    ) : null;
    // A run in flight and the history's pending changes sit below the check header.
    const runStatus = isCheck ? (
        <>
            {page.check.enabled && activeRun && (
                <CheckRunStatusRow
                    run={activeRun}
                    action={
                        page.can_run && run?.can_cancel && !cancelPending ? (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setCancelPending(true);
                                    router.post(
                                        cancelRun.url({
                                            site: site.id,
                                            check: page.check.id,
                                        }),
                                        {},
                                        {
                                            preserveScroll: true,
                                            onFinish: () =>
                                                setCancelPending(false),
                                        },
                                    );
                                }}
                            >
                                {t('Cancel')}
                            </Button>
                        ) : undefined
                    }
                />
            )}
            {page.check.enabled && run?.phase === 'late' && run.due_at && (
                <p className="text-xs text-status-warn">
                    {t('Late by {{duration}}', {
                        duration: format.duration(
                            Math.max(
                                0,
                                (Date.now() - Date.parse(run.due_at)) / 1000,
                            ),
                        ),
                    })}
                </p>
            )}
            <PendingChanges
                count={bufferedRuns.pendingCount}
                apply={bufferedRuns.apply}
            />
        </>
    ) : null;
    return (
        <>
            <Head
                title={
                    !isCheck
                        ? header.name
                        : openedForIncident && blockIncidentId !== null
                          ? `${header.name} · ${t('Incident #:id', { id: format.number(blockIncidentId) })}`
                          : `${header.name} · ${t(page.check.label_key)}`
                }
            />
            <SiteSectionsLayout
                site={site}
                client={client}
                checks={listedChecks}
                value={isCheck ? String(page.check.id) : 'site'}
                maintenance={page.maintenance}
            >
                {isCheck ? (
                    <>
                        <CheckDetail
                            requestedRun={requestedRun}
                            primaryAction={runAction}
                            actionNote={runActionNote}
                            runStatus={runStatus}
                            incident={
                                incidentBlock && (
                                    <IncidentBlock
                                        key={incidentBlock.incident.id}
                                        block={incidentBlock}
                                        site={site}
                                        client={client}
                                        mailDesign={page.mail_design}
                                        maintenance={page.maintenance}
                                        ownRun={ownRun}
                                        focusOnMount={openedForIncident}
                                    />
                                )
                            }
                            page={{ ...page, runs: bufferedRuns.rows }}
                        />
                        <IncidentsCard
                            incidents={page.incidents}
                            scope="check"
                            siteId={site.id}
                            clientId={page.header.client_id}
                            currentIncidentId={blockIncidentId}
                        />
                    </>
                ) : (
                    <>
                        <SiteOverviewHeader
                            site={site}
                            canManage={canManage}
                            runAllChecks={page.run_all_checks}
                            resumeAt={page.resume_at}
                            maintenance={page.maintenance}
                            lastDeploy={page.last_deploy}
                            settingsHref={
                                canManage || page.can_move
                                    ? siteSettings.url(site.id)
                                    : undefined
                            }
                        />
                        <SiteRunningStrip
                            site={site}
                            runAllResult={page.run_all_result}
                        />
                        <SiteAttention site={site} />
                        <SiteOverviewContent page={page} />
                        <IncidentsCard
                            incidents={page.incidents}
                            scope="site"
                            siteId={site.id}
                            clientId={page.header.client_id}
                        />
                    </>
                )}
            </SiteSectionsLayout>
        </>
    );
}
