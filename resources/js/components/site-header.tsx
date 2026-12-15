import { AbsoluteTime } from '@/components/absolute-time';
import { PageHeader } from '@/components/page-header';
import { SettingsGear } from '@/components/settings-gear';
import { PageHeaderAction } from '@/components/page-header-actions';
import { router } from '@inertiajs/react';
import { Link } from '@/components/link';
import { TextLink } from '@/components/text-link';
import { TruncatedText } from '@/components/truncated-text';
import { cn } from '@/lib/utils';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { MonitoringTime, StatusBadge } from '@/components/monitoring';
import { SiteRunAll } from '@/components/site-run-all';
import { Alert, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Tooltip,
    TooltipContent,
    TooltipDetails,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { ConfirmDialog, confirmVisit } from '@/components/confirm-dialog';
import { useFormat } from '@/hooks/use-format';
import { checkState, siteStateLabel, stateCountOrder } from '@/lib/status';
import { deployAttention } from '@/lib/attention';
import { pause, resume } from '@/routes/sites';
import { index as maintenanceIndex } from '@/routes/maintenance';

type Site = Heptapod.Data.Ui.SiteRowData;

function SitePauseAction({
    site,
    resumeAt,
}: {
    site: Site;
    resumeAt: string | null;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [until, setUntil] = useState<'manual' | 'hour' | 'tomorrow'>(
        'manual',
    );
    const [busy, setBusy] = useState(false);
    const paused = site.identity.state === 'paused';

    return (
        <>
            <PageHeaderAction
                variant="outline"
                disabled={busy}
                onClick={() => {
                    if (paused) {
                        setBusy(true);
                        router.post(
                            resume.url(site.id),
                            {},
                            {
                                preserveScroll: true,
                                onFinish: () => setBusy(false),
                            },
                        );
                    } else {
                        setOpen(true);
                    }
                }}
            >
                {t(paused ? 'Resume site' : 'Pause site')}
                {paused && resumeAt && (
                    <>
                        {' '}
                        · <AbsoluteTime value={resumeAt} />
                    </>
                )}
            </PageHeaderAction>
            {/* Pausing is reversible (Resume site), so the confirmation is neutral. */}
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={t('Pause {{name}}?', { name: site.identity.name })}
                description={t(
                    'Pausing stops checks and alerts. History and open incidents remain.',
                )}
                confirmLabel={t('Pause site')}
                onConfirm={() =>
                    confirmVisit((callbacks) =>
                        router.post(
                            pause.url(site.id),
                            { until },
                            { preserveScroll: true, ...callbacks },
                        ),
                    )
                }
            >
                <div className="space-y-1">
                    <Label id="pause-until-label">{t('Until')}</Label>
                    <RadioGroup
                        aria-labelledby="pause-until-label"
                        orientation="vertical"
                        value={until}
                        onValueChange={(value) =>
                            setUntil(value as typeof until)
                        }
                    >
                        {(['manual', 'hour', 'tomorrow'] as const).map(
                            (option) => (
                                <RadioGroupItem key={option} value={option}>
                                    {t(
                                        option === 'manual'
                                            ? 'I resume it'
                                            : option === 'hour'
                                              ? '1 hour'
                                              : 'Tomorrow 08:00',
                                    )}
                                </RadioGroupItem>
                            ),
                        )}
                    </RadioGroup>
                </div>
                {site.identity.state === 'down' && (
                    <Alert tone="warning">
                        <AlertTitle>
                            {t(
                                'This site is down. Pausing hides it and stops alerts.',
                            )}
                        </AlertTitle>
                    </Alert>
                )}
            </ConfirmDialog>
        </>
    );
}

/** "Last deploy 2 h ago · a1b2c3 · Failed": the site's newest deploy (InstanceFeature::Deploys), only once it reported one. */
function LastDeploy({
    deploy,
}: {
    deploy: Heptapod.Contracts.DeployMarkerData;
}) {
    const { t } = useTranslation();
    return (
        <span
            className="inline-flex max-w-full flex-wrap items-baseline gap-x-1 text-xs text-foreground-faint"
            data-last-deploy
        >
            <span className="whitespace-nowrap">
                {t('deploys.last')}{' '}
                <MonitoringTime
                    value={deploy.started_at}
                    className="font-mono text-xs tabular-nums"
                />
            </span>
            {deploy.ref && (
                <span className="inline-flex min-w-0 items-baseline gap-x-1">
                    ·
                    <TruncatedText
                        label={t('deploys.last')}
                        content={deploy.ref}
                    >
                        <span className="max-w-28 truncate font-mono">
                            {deploy.ref}
                        </span>
                    </TruncatedText>
                </span>
            )}
            {deploy.status && (
                <span
                    className={cn(
                        'whitespace-nowrap',
                        deploy.status === 'failed' && 'text-status-down',
                    )}
                >
                    · {t(`deploys.status.${deploy.status}`)}
                </span>
            )}
        </span>
    );
}

/**
 * The site page header, the one home of the site-wide actions: the site state as h1, Run all checks… as primary,
 * Maintenance and Pause site / Resume site in More actions, the freshness warning as its notice.
 */
export function SiteOverviewHeader({
    site,
    canManage,
    runAllChecks,
    resumeAt,
    maintenance,
    settingsHref,
    lastDeploy = null,
}: {
    /** The site's newest deploy; null while deploys are off or it never reported one, and then nothing shows. */
    lastDeploy?: Heptapod.Contracts.DeployMarkerData | null;
    /** The site's settings page, for those who may open it: the gear beside the primary action. */
    settingsHref?: string;
    site: Site;
    canManage: boolean;
    runAllChecks: Heptapod.Data.Ui.RunAllCheckData[];
    resumeAt: string | null;
    maintenance: Heptapod.Data.Ui.MaintenanceSiteHeaderData | null;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const enabledChecks = site.checks.filter((check) => check.enabled);
    const deploy = deployAttention(site);
    const attentionSummary = [
        ...(deploy ? [t(`deploys.status.${deploy.status}`)] : []),
        ...stateCountOrder
            .filter((state) => state !== 'ok')
            .flatMap((state) => {
                const count = enabledChecks.filter(
                    (check) => checkState(check) === state,
                ).length;
                return count ? [t(`site.checks.${state}`, { count })] : [];
            }),
    ].join(', ');
    const title = site.identity.deleting
        ? t('site.deleting')
        : site.identity.state === 'paused'
          ? t('site_overview.paused')
          : attentionSummary ||
            t(enabledChecks.length ? 'All checks OK' : 'No checks enabled');
    const incidentStartedAt = enabledChecks
        .flatMap((check) =>
            check.open_incident_started_at
                ? [check.open_incident_started_at]
                : [],
        )
        .sort()[0];
    const staleCount = site.checks.filter(
        (check) => check.not_fresh && !check.freshness_suppressed_by,
    ).length;
    // Without a current window, managers go straight to the new-window sheet for this site; otherwise to its windows.
    const scheduleMaintenance = canManage && maintenance?.id == null;
    const maintenanceLink = (
        <PageHeaderAction variant="outline" asChild>
            <Link
                href={maintenanceIndex.url({
                    query: scheduleMaintenance
                        ? { site_id: site.id, new: 1 }
                        : { site_id: site.id },
                })}
            >
                {t(
                    maintenance?.state === 'active'
                        ? 'Maintenance active'
                        : scheduleMaintenance
                          ? 'Schedule maintenance'
                          : 'Maintenance',
                )}
            </Link>
        </PageHeaderAction>
    );
    const runAllAction =
        canManage &&
        site.identity.state !== 'paused' &&
        runAllChecks.length > 0 ? (
            <SiteRunAll site={site} plans={runAllChecks} />
        ) : null;
    const maintenanceSourceTime =
        maintenance?.startsAt && maintenance.endsAt
            ? format.windowSourceTime(
                  maintenance.startsAt,
                  maintenance.endsAt,
                  maintenance.timezone,
              )
            : null;
    const secondaryActionCount =
        Number(Boolean(canManage || maintenance)) +
        Number(canManage && !site.identity.deleting);
    return (
        <PageHeader
            title={title}
            description=""
            metadata={
                <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                    <StatusBadge
                        state={site.identity.state}
                        label={siteStateLabel(site)}
                    />
                    {incidentStartedAt && (
                        <span className="text-xs text-foreground-faint">
                            {t('Since')}{' '}
                            <MonitoringTime
                                value={incidentStartedAt}
                                mode="since"
                                className="font-mono text-xs tabular-nums"
                            />
                        </span>
                    )}
                    <TextLink
                        external
                        url
                        variant="secondary"
                        href={site.identity.url}
                        className="text-xs"
                    >
                        {new URL(site.identity.url).host}
                    </TextLink>
                    {site.tags.map((tag) => (
                        <Badge key={tag} variant="outline">
                            {tag}
                        </Badge>
                    ))}
                    {lastDeploy && <LastDeploy deploy={lastDeploy} />}
                </div>
            }
            notices={
                staleCount > 0 && (
                    <Alert tone="warning">
                        <AlertTitle>
                            {t('freshness.site', { count: staleCount })}
                        </AlertTitle>
                    </Alert>
                )
            }
            // One primary per site header: Run all checks. Everything else is in More actions.
            primaryAction={runAllAction}
            gear={
                settingsHref && (
                    <SettingsGear
                        label={t('Site settings')}
                        href={settingsHref}
                    />
                )
            }
            // Exactly one primary plus More actions, even for a single secondary. Without a primary
            // (never leave only a More menu) the secondary actions stay buttons.
            overflowSecondary={runAllAction != null ? 'always' : false}
            secondaryActionCount={secondaryActionCount}
            secondaryActions={
                secondaryActionCount > 0 && (
                    <>
                        {(canManage || maintenance) &&
                            (maintenance?.id != null ? (
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        {maintenanceLink}
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        <TooltipDetails
                                            subject={t('Maintenance')}
                                            facts={[
                                                ...(maintenance.reason
                                                    ? [maintenance.reason]
                                                    : []),
                                                ...(maintenance.startsAt &&
                                                maintenance.endsAt
                                                    ? [
                                                          `${format.exact(maintenance.startsAt)} – ${format.exact(maintenance.endsAt)}`,
                                                          ...(maintenanceSourceTime
                                                              ? [
                                                                    maintenanceSourceTime,
                                                                ]
                                                              : []),
                                                      ]
                                                    : []),
                                            ]}
                                            status={{
                                                state: 'maintenance',
                                                label: t(
                                                    maintenance.state ===
                                                        'active'
                                                        ? 'Active'
                                                        : 'Scheduled',
                                                ),
                                            }}
                                        />
                                    </TooltipContent>
                                </Tooltip>
                            ) : (
                                maintenanceLink
                            ))}
                        {canManage && !site.identity.deleting && (
                            <SitePauseAction site={site} resumeAt={resumeAt} />
                        )}
                    </>
                )
            }
        />
    );
}
