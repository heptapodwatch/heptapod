import { Head, router, usePage } from '@inertiajs/react';
import { ArrowRight, Globe, Plus } from 'lucide-react';
import { Fragment, useMemo, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { AlertingNotices } from '@/components/alerting-notices';
import { EmptyState } from '@/components/empty-state';
import { Link } from '@/components/link';
import { MonitoringHealthNotices } from '@/components/monitoring-health-notices';
import { StatusBadge, StatusDot } from '@/components/monitoring';
import { PageContainer } from '@/components/page-container';
import { PageHeader } from '@/components/page-header';
import { PendingChanges } from '@/components/pending-changes';
import { SectionHeading } from '@/components/section-heading';
import { SitesStateRing, tileColumns } from '@/components/sites-state-ring';
import { SitesTable } from '@/components/sites-table';
import { SummaryList, SummaryRow } from '@/components/summary-row';
import { TextLink } from '@/components/text-link';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useBufferedPage } from '@/hooks/use-buffered-changes';
import { useFlip } from '@/hooks/use-flip';
import { useFormat } from '@/hooks/use-format';
import { useLiveReload } from '@/hooks/use-live';
import { stateCountOrder, statusLabels } from '@/lib/status';
import { index as serversIndex, show as serverShow } from '@/routes/servers';
import { create as sitesCreate, index as sitesIndex } from '@/routes/sites';
import { health as systemHealth } from '@/routes/system';

type Tiles = Heptapod.Data.Ui.DashboardTilesData;

/** No site, server or issue in any state: the base of a box's ring. */
const noStates: Tiles = {
    sites: 0,
    down: 0,
    check_errors: 0,
    warning: 0,
    pending: 0,
    paused: 0,
    open_incidents: 0,
    uptime: null,
    certificates_expiring: 0,
    cron_jobs_failing: 0,
    ok: 0,
    failed: 0,
    maintenance: 0,
    disabled: 0,
    unavailable: 0,
};

/**
 * Status: does anything need me? One box per watched kind (sites, servers, the instance) with its state ring and one
 * sentence, then what needs attention in each. A kind with nothing to report takes one line.
 */
export default function Status({
    sites,
    sites_history,
    sites_pagination: latestPagination,
    sort,
    clients,
    tiles,
    attention_total,
    servers,
    system,
    can_create,
}: Heptapod.Data.Ui.StatusPageData) {
    useLiveReload(
        ['state.changed'],
        [
            'sites',
            'sites_history',
            'sites_pagination',
            'clients',
            'tiles',
            'attention_total',
            'servers',
            'system',
        ],
    );
    const { t } = useTranslation();
    const format = useFormat();
    // Merged before buffering, so a held row keeps the uptime it was shown with.
    const rows = useMemo(() => {
        const byId = new Map(
            sites_history.map((entry) => [entry.site_id, entry]),
        );
        return sites.map((site) => ({
            ...site,
            uptime: byId.get(site.id)?.uptime ?? site.uptime,
        }));
    }, [sites, sites_history]);
    // Reorders, additions and removals wait behind "N new changes" while the list is read, as on Sites.
    const buffered = useBufferedPage(
        rows,
        latestPagination,
        (site) => site.id,
        {
            ownResponseProp: 'sites',
        },
    );
    const sites_pagination = buffered.pagination;
    const { ref: rowsRef, flip } = useFlip<HTMLDivElement>();
    const serverIssues = servers?.issues ?? [];
    // The servers ring counts what the Heptapod mark counts (ShellMarkData), so the two never disagree.
    const health = usePage().props.overallHealth;
    const mark = health?.mark;
    const serversFailed = mark?.servers_failed ?? 0;
    const serversUnchecked = mark?.servers_check_error ?? 0;
    // `none`: what the box says while there is nothing of its kind yet.
    const count = (
        total: number,
        attention: number,
        ok: number,
        none: string,
    ) =>
        total === 0
            ? t(none)
            : attention > 0
              ? t('status.need_attention', { count: attention, total })
              : ok < total
                ? t('status.some_ok', { count: ok, total })
                : t('status.all_ok', { count: total });
    const serversOk =
        (servers?.total ?? 0) -
        serversFailed -
        serversUnchecked -
        (servers?.awaiting ?? 0);
    return (
        <>
            <Head title={t('Status')} />
            <PageContainer>
                <PageHeader
                    title={t('Status')}
                    description=""
                    notices={
                        <>
                            <MonitoringHealthNotices />
                            <AlertingNotices />
                        </>
                    }
                />
                <div data-status-boxes className="grid gap-4 md:grid-cols-3">
                    <SummaryBox
                        title={t('Sites')}
                        href={sitesIndex.url()}
                        tiles={tiles}
                        sentence={
                            // While monitoring is stopped, the states are only the last known ones.
                            health?.status === 'down' && tiles.sites > 0
                                ? t('We cannot confirm the current state.')
                                : count(
                                      tiles.sites,
                                      attention_total,
                                      tiles.ok,
                                      'status.no_sites',
                                  )
                        }
                        detail={stateCountOrder
                            .filter(
                                (state) =>
                                    state !== 'ok' &&
                                    Number(tiles[tileColumns[state]]) > 0,
                            )
                            .map(
                                (state) =>
                                    `${format.number(Number(tiles[tileColumns[state]]))} ${t(statusLabels[state])}`,
                            )}
                    />
                    {servers && (
                        <SummaryBox
                            title={t('servers.title')}
                            href={serversIndex.url()}
                            tiles={{
                                ...noStates,
                                sites: servers.total,
                                check_errors: serversUnchecked,
                                failed: serversFailed,
                                // As on Servers: a server awaiting its first report is Pending, never OK.
                                pending: servers.awaiting,
                                ok: serversOk,
                            }}
                            sentence={count(
                                servers.total,
                                serversFailed + serversUnchecked,
                                serversOk,
                                'status.no_servers',
                            )}
                            totalFact={t('status.servers_count', {
                                count: servers.total,
                            })}
                            detail={[
                                ...new Set(
                                    serverIssues.map((issue) => issue.name),
                                ),
                                ...(servers.awaiting > 0
                                    ? [
                                          `${format.number(servers.awaiting)} ${t('servers.state.awaiting')}`,
                                      ]
                                    : []),
                            ]}
                        />
                    )}
                    {system && (
                        <SummaryBox
                            title={t('System')}
                            href={systemHealth.url()}
                            tiles={{
                                ...noStates,
                                sites: 1,
                                check_errors: system.length,
                                ok: system.length > 0 ? 0 : 1,
                            }}
                            totalFact={null}
                            sentence={
                                system[0]
                                    ? t(system[0].title_key, system[0].details)
                                    : t('status.system_ok')
                            }
                            detail={
                                system.length > 1
                                    ? [
                                          t('status.and_more', {
                                              count: system.length - 1,
                                          }),
                                      ]
                                    : []
                            }
                        />
                    )}
                </div>
                <section className="space-y-3" data-status-sites>
                    <SectionTitle
                        title={t('Sites')}
                        count={sites_pagination.total}
                        link={{ href: sitesIndex.url(), label: t('All sites') }}
                    />
                    <PendingChanges
                        count={buffered.pendingCount}
                        apply={() => flip(buffered.apply)}
                    />
                    {buffered.rows.length > 0 ? (
                        <SitesTable
                            ref={rowsRef}
                            attention
                            sites={buffered.rows}
                            clients={clients}
                            sort={sort}
                            onSort={(next) =>
                                router.get(
                                    '/status',
                                    { sort: next },
                                    {
                                        only: [
                                            'sites',
                                            'sites_history',
                                            'sites_pagination',
                                            'sort',
                                        ],
                                        preserveState: true,
                                        preserveScroll: true,
                                    },
                                )
                            }
                            empty={null}
                            count={t('{{count}} sites', {
                                count: sites_pagination.total,
                                formattedCount: format.number(
                                    sites_pagination.total,
                                ),
                            })}
                            pagination={sites_pagination}
                        />
                    ) : tiles.sites === 0 ? (
                        <EmptyState
                            icon={Globe}
                            title={t('No sites monitored yet')}
                            description={t('Add a site to start monitoring.')}
                            action={
                                can_create && (
                                    <Button asChild>
                                        <Link href={sitesCreate.url()}>
                                            <Plus />
                                            {t('Add site')}
                                        </Link>
                                    </Button>
                                )
                            }
                        />
                    ) : (
                        <AllClear>{t('status.sites_ok')}</AllClear>
                    )}
                </section>
                {servers && (
                    <section className="space-y-3" data-status-servers>
                        <SectionTitle
                            title={t('servers.title')}
                            count={serverIssues.length}
                            link={{
                                href: serversIndex.url(),
                                label: t('status.all_servers'),
                            }}
                        />
                        {serverIssues.length > 0 ? (
                            <IssueList>
                                {serverIssues.map((issue) => (
                                    <IssueRow
                                        key={issue.id}
                                        href={
                                            issue.server_id === null
                                                ? serversIndex.url()
                                                : serverShow.url(
                                                      issue.server_id,
                                                  )
                                        }
                                        badge={
                                            <StatusBadge
                                                state={
                                                    issue.kind === 'no_report'
                                                        ? 'check-error'
                                                        : 'failed'
                                                }
                                                label={issue.name}
                                            />
                                        }
                                        title={issue.server_name}
                                        detail={issue.summary}
                                        since={issue.opened_at}
                                    />
                                ))}
                            </IssueList>
                        ) : (
                            <AllClear>{t('status.servers_ok')}</AllClear>
                        )}
                    </section>
                )}
                {system && (
                    <section className="space-y-3" data-status-system>
                        <SectionTitle
                            title={t('System')}
                            count={system.length}
                            link={{
                                href: systemHealth.url(),
                                label: t('System health'),
                            }}
                        />
                        {system.length > 0 ? (
                            <IssueList>
                                {system.map((issue) => (
                                    <IssueRow
                                        key={`${issue.kind}:${issue.scope}`}
                                        href={systemHealth.url()}
                                        // System-health failures use the Check error shape, never the Down halo (UI rules).
                                        badge={
                                            <StatusBadge state="check-error" />
                                        }
                                        title={t(
                                            issue.title_key,
                                            issue.details,
                                        )}
                                        detail={t(
                                            issue.action_key,
                                            issue.details,
                                        )}
                                        since={issue.openedAt}
                                    />
                                ))}
                            </IssueList>
                        ) : (
                            <AllClear>{t('status.system_clear')}</AllClear>
                        )}
                    </section>
                )}
            </PageContainer>
        </>
    );
}

/** One watched kind at a glance, in the anatomy of the site page's Uptime card: title, a link, one sentence, one ring. */
function SummaryBox({
    title,
    href,
    tiles,
    sentence,
    detail,
    totalFact,
}: {
    title: string;
    href: string;
    tiles: Tiles;
    sentence: string;
    /** Facts in one muted line; each wraps only as a whole. */
    detail: string[];
    /** See SitesStateRing. */
    totalFact?: string | null;
}) {
    const { t } = useTranslation();
    return (
        <Card className="min-w-0">
            <CardHeader>
                <CardTitle>
                    <SectionHeading>{title}</SectionHeading>
                </CardTitle>
                <CardAction>
                    <Button asChild variant="ghost">
                        <Link href={href}>
                            {t('Open')}
                            <span className="sr-only"> {title}</span>
                            <ArrowRight aria-hidden="true" />
                        </Link>
                    </Button>
                </CardAction>
            </CardHeader>
            <CardContent className="flex items-center gap-4">
                <SitesStateRing
                    tiles={tiles}
                    label={title}
                    totalFact={totalFact}
                />
                <div className="min-w-0 space-y-0.5">
                    <p className="font-medium break-words">{sentence}</p>
                    {detail.length > 0 && (
                        <p className="text-xs text-muted-foreground">
                            {detail.map((fact, index) => (
                                <Fragment key={fact}>
                                    {index > 0 && ' · '}
                                    <span className="whitespace-nowrap">
                                        {fact}
                                    </span>
                                </Fragment>
                            ))}
                        </p>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}

function SectionTitle({
    title,
    count,
    link,
}: {
    title: string;
    count: number;
    link: { href: string; label: string };
}) {
    return (
        <div className="flex items-center justify-between gap-3">
            <div className="flex items-baseline gap-2">
                <SectionHeading>{title}</SectionHeading>
                {count > 0 && (
                    <span className="font-mono text-xs text-muted-foreground tabular-nums">
                        {count}
                    </span>
                )}
            </div>
            {/* A 16 px line: the hit area grows to 24 px on touch screens. */}
            <TextLink
                variant="secondary"
                className="relative text-xs after:absolute after:-inset-1.5 sm:after:hidden"
                href={link.href}
            >
                {link.label}
            </TextLink>
        </div>
    );
}

function IssueList({ children }: { children: ReactNode }) {
    return (
        <Card className="overflow-hidden">
            <SummaryList>{children}</SummaryList>
        </Card>
    );
}

/** One open server or system issue: its state, what is wrong and since when; the whole row opens its page. */
function IssueRow({
    href,
    badge,
    title,
    detail,
    since,
}: {
    href: string;
    badge: ReactNode;
    title: string;
    detail: string;
    since: string;
}) {
    return (
        <SummaryRow
            href={href}
            badge={badge}
            meta={<AbsoluteTime value={since} mode="listTime" />}
        >
            <span className="block font-medium break-words">{title}</span>
            <span className="mt-0.5 block text-xs break-words text-muted-foreground">
                {detail}
            </span>
        </SummaryRow>
    );
}

/** A kind with nothing to report takes one quiet line. */
function AllClear({ children }: { children: ReactNode }) {
    return (
        <p className="flex items-center gap-2 text-sm text-muted-foreground">
            <StatusDot state="ok" />
            {children}
        </p>
    );
}
