import { Cpu, Server } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { EntityLink } from '@/components/entity-link';
import {
    ListTable,
    type ListColumn,
    type ListSort,
} from '@/components/list-table';
import { StatusBadge } from '@/components/monitoring';
import { SiteAvatar } from '@/components/site-avatar';
import { TooltipHint, TruncatedText } from '@/components/truncated-text';
import { rowEmphasisClass } from '@/components/ui/table';
import { useFormat } from '@/hooks/use-format';
import { checkTypes } from '@/lib/check-types';
import { incidentState } from '@/lib/status';
import type { SiteState } from '@/types/monitoring';
import { incidentUrl } from '@/lib/incident-url';
import { index as serversIndex, show as serverShow } from '@/routes/servers';
import { health as systemHealth } from '@/routes/system';

type Row = Heptapod.Data.Ui.IncidentListRowData;

const causeLabels = {
    errored: 'Check could not run',
    failed: 'Check failed',
} satisfies Record<Heptapod.Enums.IncidentCause, string>;

/** Server and system rows have no avatar; their nav icon in the avatar's box keeps the name column aligned. */
function TypeMark({ icon: Icon }: { icon: typeof Server }) {
    return (
        <span
            aria-hidden
            className="inline-flex size-6 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
        >
            <Icon className="size-3.5" />
        </span>
    );
}

export function incidentRowHref(row: Row): string {
    if (row.incident) return incidentUrl(row.incident.site_id, row.incident);
    if (row.server_issue)
        return row.server_issue.server_id === null
            ? serversIndex.url()
            : serverShow.url(row.server_issue.server_id);
    return systemHealth.url();
}

/** An issue that ended without recovering (its server removed, its mount ignored) is Closed, never Resolved. */
function stateLabel(row: Row): string {
    if (!row.resolved_at) return 'incidents.state.open';
    return row.server_issue?.closed_reason ? 'Closed' : 'Resolved';
}

function rowState(row: Row): SiteState {
    if (row.incident) return incidentState(row.incident);
    if (row.resolved_at) return 'ok';
    // A server or system issue uses the Status page's marks: "No report" and system issues are Check errors, never Down.
    return row.server_issue && row.server_issue.kind !== 'no_report'
        ? 'failed'
        : 'check-error';
}

/** The Incidents list's server sorts (IncidentsReader::Sorts), shared by its headers and the FilterBar's Sort. */
export function useIncidentSortColumns() {
    const { t } = useTranslation();
    return {
        state: { header: t('State'), sort: { key: 'state' } },
        started: {
            header: t('Started'),
            sort: { key: 'started', firstDirection: 'descending' },
        },
        duration: {
            header: t('Duration'),
            sort: { key: 'duration', firstDirection: 'descending' },
        },
    } satisfies Record<string, { header: string; sort: ListSort }>;
}

/**
 * The one incidents table: site incidents, server issues and system issues, State Open / Resolved (Closed), `#12` for a site
 * incident. `client` scope (a client's page) leaves out the client line.
 */
export function IncidentsTable({
    rows,
    scope = 'all',
    siteOnly,
    empty,
    count,
    pagination,
    footerExtra,
    sort,
    onSort,
}: {
    rows: Row[];
    scope?: 'all' | 'client';
    /** The list can only hold site incidents: the name column is headed Site. */
    siteOnly: boolean;
    empty: ReactNode;
    count: ReactNode;
    pagination?: Heptapod.Contracts.PaginationData;
    footerExtra?: ReactNode;
    /** The server's current sort (`state`, `-duration`, …); headers sort only when `onSort` is given. */
    sort?: string;
    onSort?: (sort: string) => void;
}) {
    const { t } = useTranslation();
    const sortColumns = useIncidentSortColumns();
    const format = useFormat();
    const incidentLabel = (incident: Heptapod.Data.Ui.IncidentData) =>
        t('Open incident {{id}} for {{site}}', {
            id: incident.id,
            site: incident.site_name,
        });
    const name = (row: Row, linked: boolean) => {
        const href = linked ? incidentRowHref(row) : undefined;
        if (row.incident) {
            const incident = row.incident;
            return (
                <span className="min-w-0">
                    <EntityLink
                        name={incident.site_name}
                        href={href}
                        insideLink={!linked}
                        ariaLabel={linked ? incidentLabel(incident) : undefined}
                        className="flex"
                        icon={
                            <SiteAvatar
                                name={incident.site_name}
                                iconUrl={incident.icon_url}
                                iconBacking={incident.icon_backing}
                            />
                        }
                    />
                    <span className="mt-1 flex min-w-0 items-center gap-2 text-xs text-muted-foreground">
                        {scope === 'all' && row.client_name !== null && (
                            <TruncatedText
                                label={t('Client')}
                                content={row.client_name}
                            >
                                <span className="truncate">
                                    {row.client_name} ·
                                </span>
                            </TruncatedText>
                        )}
                        <span className="shrink-0 font-mono">
                            #{format.number(incident.id)}
                        </span>
                    </span>
                </span>
            );
        }
        return (
            <EntityLink
                name={
                    row.server_issue
                        ? row.server_issue.server_name
                        : t('System health')
                }
                href={href}
                insideLink={!linked}
                className="flex"
                icon={<TypeMark icon={row.server_issue ? Server : Cpu} />}
            />
        );
    };
    const check = (row: Row) =>
        row.incident
            ? t(checkTypes[row.incident.check].label)
            : t(row.server_issue ? 'Server' : 'System');
    const cause = (row: Row) => {
        if (row.incident) {
            const incident = row.incident;
            return format.issueHeadline({
                ...incident,
                fallback: incident.summary
                    ? format.summary(incident.summary, incident.summary_params)
                    : t(causeLabels[incident.cause]),
            });
        }
        if (row.server_issue)
            return [row.server_issue.summary, row.server_issue.closed_reason]
                .filter(Boolean)
                .join(' · ');
        const issue = row.system_issue;
        return issue ? t(issue.title_key, issue.details) : '';
    };
    const cells = (row: Row, linked = false) => [
        <StatusBadge
            key="state"
            state={rowState(row)}
            label={t(stateLabel(row))}
        />,
        <span key="name" className="min-w-0">
            {name(row, linked)}
        </span>,
        <TruncatedText
            key="check"
            label={t(siteOnly ? 'Check' : 'Source')}
            content={check(row)}
        >
            <span className="block truncate text-xs text-muted-foreground">
                {check(row)}
            </span>
        </TruncatedText>,
        <TruncatedText key="cause" label={t('Cause')} content={cause(row)}>
            <span className="min-w-0 truncate text-xs text-muted-foreground">
                {cause(row)}
            </span>
        </TruncatedText>,
        <AbsoluteTime
            key="started"
            value={row.started_at}
            label={t('Started')}
            className="text-xs text-muted-foreground"
        />,
        <TooltipHint
            key="duration"
            label={t('Duration')}
            content={format.duration(row.duration_seconds)}
        >
            <span className="font-mono text-xs tabular-nums">
                {format.compactDuration(row.duration_seconds)}
            </span>
        </TooltipHint>,
    ];
    return (
        <ListTable
            rows={rows}
            rowKey={(row) => row.key}
            rowHref={incidentRowHref}
            rowClassName={(row) => rowEmphasisClass(rowState(row))}
            breakpoint="xl"
            tableClassName="table-fixed"
            columns={(
                [
                    {
                        id: 'state',
                        ...sortColumns.state,
                        className: 'w-28',
                    },
                    {
                        id: 'name',
                        header: t(siteOnly ? 'Site' : 'Name'),
                        className: 'w-[26%]',
                    },
                    {
                        id: 'check',
                        header: t(siteOnly ? 'Check' : 'Source'),
                        className: 'w-40',
                    },
                    { id: 'cause', header: t('Cause') },
                    {
                        id: 'started',
                        ...sortColumns.started,
                        className: 'w-40',
                    },
                    {
                        id: 'duration',
                        ...sortColumns.duration,
                        align: 'end',
                        className: 'w-28',
                    },
                ] satisfies Omit<ListColumn<Row>, 'cell'>[]
            ).map((column, index) => ({
                ...column,
                cell: (row: Row) => cells(row, true)[index],
            }))}
            card={(row) =>
                cells(row).map((cell, index) => (
                    <span key={index} className="min-w-0">
                        {cell}
                    </span>
                ))
            }
            empty={empty}
            count={count}
            pagination={pagination}
            footerExtra={footerExtra}
            sort={sort}
            onSort={onSort}
        />
    );
}
