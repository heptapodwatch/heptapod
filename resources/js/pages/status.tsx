import { Head, router } from '@inertiajs/react';
import { ArrowRight, ChevronRight } from 'lucide-react';
import { useMemo, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { AlertingNotices } from '@/components/alerting-notices';
import { rowTargetClass } from '@/components/entity-link';
import { Link } from '@/components/link';
import { StatusBadge, StatusDot } from '@/components/monitoring';
import { PageContainer } from '@/components/page-container';
import { PageHeader } from '@/components/page-header';
import { PendingChanges } from '@/components/pending-changes';
import { SectionHeading } from '@/components/section-heading';
import { SitesStateRing, tileColumns } from '@/components/sites-state-ring';
import { SitesTable } from '@/components/sites-table';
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
import { cn } from '@/lib/utils';
import { index as serversIndex, show as serverShow } from '@/routes/servers';
import { index as sitesIndex } from '@/routes/sites';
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
    // A server that only stopped reporting could not be checked; any other open issue is a failure.
    const unreported = new Set(
        serverIssues
            .filter(
                (issue) =>
                    issue.kind === 'no_report' &&
                    !serverIssues.some(
                        (other) =>
                            other.server_id === issue.server_id &&
                            other.kind !== 'no_report',
                    ),
            )
            .map((issue) => issue.server_id),
    ).size;
    const count = (total: number, attention: number) =>
        attention > 0
            ? t('status.need_attention', { count: attention, total })
            : t('status.all_ok', { count: total });
    return (
        <>
            <Head title={t('Status')} />
            <PageContainer>
                <PageHeader
                    title={t('Status')}
                    description=""
                    notices={<AlertingNotices />}
                />
                <div data-status-boxes className="grid gap-4 md:grid-cols-3">
                    <SummaryBox
                        title={t('Sites')}
                        href={sitesIndex.url()}
                        tiles={tiles}
                        sentence={count(tiles.sites, attention_total)}
                        detail={stateCountOrder
                            .filter(
                                (state) =>
                                    state !== 'ok' &&
                                    Number(tiles[tileColumns[state]]) > 0,
                            )
                            .map(
                                (state) =>
                                    `${format.number(Number(tiles[tileColumns[state]]))} ${t(statusLabels[state])}`,
                            )
                            .join(' · ')}
                    />
                    {servers && (
                        <SummaryBox
                            title={t('servers.title')}
                            href={serversIndex.url()}
                            tiles={{
                                ...noStates,
                                sites: servers.total,
                                check_errors: unreported,
                                failed: servers.with_issues - unreported,
                                ok: servers.total - servers.with_issues,
                            }}
                            sentence={count(servers.total, servers.with_issues)}
                            detail={[
                                ...new Set(
                                    serverIssues.map((issue) => issue.name),
                                ),
                            ].join(' · ')}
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
                            sentence={
                                system[0]
                                    ? t(system[0].title_key, system[0].details)
                                    : t('status.system_ok')
                            }
                            detail={
                                system.length > 1
                                    ? t('status.and_more', {
                                          count: system.length - 1,
                                      })
                                    : ''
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
                                        href={serverShow.url(issue.server_id)}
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
                            <AllClear>{t('status.system_ok')}</AllClear>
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
}: {
    title: string;
    href: string;
    tiles: Tiles;
    sentence: string;
    detail: string;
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
                            <ArrowRight aria-hidden="true" />
                        </Link>
                    </Button>
                </CardAction>
            </CardHeader>
            <CardContent className="flex items-center gap-4">
                <SitesStateRing tiles={tiles} label={title} />
                <div className="min-w-0 space-y-0.5">
                    <p className="font-medium break-words">{sentence}</p>
                    {detail && (
                        <p className="text-xs text-muted-foreground">
                            {detail}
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
            <TextLink variant="secondary" className="text-xs" href={link.href}>
                {link.label}
            </TextLink>
        </div>
    );
}

function IssueList({ children }: { children: ReactNode }) {
    return (
        <Card className="overflow-hidden">
            <ul className="divide-y divide-border-soft">{children}</ul>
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
        <li>
            {/* The row body does not prefetch: sweeping the pointer over a list would request one page per row. */}
            <Link
                href={href}
                prefetch={false}
                className={cn(
                    rowTargetClass,
                    'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3',
                )}
            >
                <span className="shrink-0 sm:w-36">{badge}</span>
                <span className="min-w-0 flex-1 basis-48 space-y-0.5">
                    <span className="block font-medium break-words">
                        {title}
                    </span>
                    <span className="block text-xs break-words text-muted-foreground">
                        {detail}
                    </span>
                </span>
                <span className="shrink-0 font-mono text-xs text-foreground-faint tabular-nums">
                    <AbsoluteTime value={since} mode="listTime" />
                </span>
                <ChevronRight
                    aria-hidden
                    className="size-4 shrink-0 text-muted-foreground"
                />
            </Link>
        </li>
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
