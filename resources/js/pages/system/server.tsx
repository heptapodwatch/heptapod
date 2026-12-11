import { Head, router, usePoll } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Server as ServerIcon } from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { MonitoringTime } from '@/components/monitoring';
import { PageContainer } from '@/components/page-container';
import { PageHeader } from '@/components/page-header';
import { ServerIssueNotice } from '@/components/server-issue-notice';
import { ServerSettingsSheet } from '@/components/server-manage';
import { ServerMetricCharts } from '@/components/server-metric-charts';
import { ServerSummaryStrip } from '@/components/server-metrics';
import {
    ServerAddress,
    ServerFacts,
    ServerStateBadge,
} from '@/components/server-values';
import { SettingsGear } from '@/components/settings-gear';
import { TextLink, TextLinkButton } from '@/components/text-link';
import { index as incidentsIndex } from '@/routes/incidents';
import { update } from '@/routes/system/server';
import 'virtual:page-catalog/servers';

/**
 * System → Server: Heptapod's own host, reported by the agent every install runs (the host-agent service), on the
 * server page's views. Its issues are system issues; there is nothing to install, link, rename or remove.
 */
export default function HostServer({
    server,
    defaults,
    history,
    metrics,
    verdicts,
}: Heptapod.Addons.Servers.Data.HostServerPageData) {
    const { t } = useTranslation();
    const awaiting = server.state === 'awaiting';
    const [settings, setSettings] = useState(false);
    // As on the server page: values every 15 s, the 24-hour summary every minute, charts and verdicts every 5 minutes.
    usePoll(15_000, { only: ['server'] });
    usePoll(60_000, { only: ['metrics'] });
    usePoll(300_000, { only: ['history', 'verdicts'] });
    const wasAwaiting = useRef(awaiting);
    useEffect(() => {
        if (wasAwaiting.current && !awaiting)
            router.reload({ only: ['metrics', 'history', 'verdicts'] });
        wasAwaiting.current = awaiting;
    }, [awaiting]);
    return (
        <>
            <Head title={t('system.server.title')} />
            <PageContainer>
                <PageHeader
                    title={t('system.server.title')}
                    description={t('system.server.description')}
                    notices={
                        server.issues.length > 0 ? (
                            <>
                                {server.issues.map((issue) => (
                                    <ServerIssueNotice
                                        key={issue.id}
                                        issue={issue}
                                        snoozedUntil={null}
                                    />
                                ))}
                            </>
                        ) : undefined
                    }
                    metadata={
                        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                            <ServerStateBadge server={server} />
                            {server.last_report_at && (
                                <span className="text-xs text-foreground-faint">
                                    {t('servers.last_report')}{' '}
                                    <MonitoringTime
                                        value={server.last_report_at}
                                        className="font-mono text-xs tabular-nums"
                                    />
                                </span>
                            )}
                            <TextLink
                                className="text-xs"
                                href={incidentsIndex.url({
                                    query: {
                                        'filter[type]': 'system',
                                        'filter[period]': 'all',
                                    },
                                })}
                            >
                                {t('Past incidents')}
                            </TextLink>
                        </div>
                    }
                    meta={
                        server.hostname !== null || server.values ? (
                            <>
                                <ServerAddress server={server} />
                                {server.values && (
                                    <ServerFacts values={server.values} />
                                )}
                            </>
                        ) : undefined
                    }
                    gear={
                        <SettingsGear
                            label={t('servers.settings.title')}
                            onClick={() => setSettings(true)}
                        />
                    }
                />
                {awaiting ? (
                    <EmptyState
                        icon={ServerIcon}
                        title={t('system.server.awaiting.title')}
                        description={t('system.server.awaiting.description')}
                    />
                ) : (
                    <>
                        {server.values && metrics && (
                            <ServerSummaryStrip
                                server={{ ...server, values: server.values }}
                                metrics={metrics}
                                verdicts={verdicts}
                            />
                        )}
                        {server.ignored_mounts.length > 0 && (
                            <p className="text-xs text-muted-foreground">
                                {t('servers.mounts.hidden', {
                                    mounts: server.ignored_mounts.join(', '),
                                })}{' '}
                                <TextLinkButton
                                    onClick={() => setSettings(true)}
                                >
                                    {t('servers.mounts.change')}
                                </TextLinkButton>
                            </p>
                        )}
                        {server.values && metrics && (
                            <ServerMetricCharts
                                history={history}
                                disks={server.disks}
                                values={server.values}
                                thresholds={server.thresholds}
                                metrics={metrics}
                            />
                        )}
                    </>
                )}
            </PageContainer>
            <ServerSettingsSheet
                open={settings}
                onOpenChange={setSettings}
                server={server}
                defaults={defaults}
                action={update.url()}
                renamable={false}
            />
        </>
    );
}
