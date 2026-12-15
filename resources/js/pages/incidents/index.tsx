import {
    filterValues,
    filtersActive,
    ListFilterBar,
} from '@/components/list-filter-bar';
import {
    IncidentsTable,
    useIncidentSortColumns,
} from '@/components/incidents-table';
import { ListSortSelect } from '@/components/list-table';
import { Siren } from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { PageHeader } from '@/components/page-header';
import { PageContainer } from '@/components/page-container';
import { ExportButton, type ExportScope } from '@/components/export-sheet';
import { Head, router } from '@inertiajs/react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { PendingChanges } from '@/components/pending-changes';
import { useBufferedPage } from '@/hooks/use-buffered-changes';
import { useFormat } from '@/hooks/use-format';
import { useLiveReload } from '@/hooks/use-live';
import {
    exportMethod as exportIncidents,
    index as incidentsIndex,
} from '@/routes/incidents';

export default function IncidentsIndex({
    incidents,
    filters,
    sort,
    incidents_pagination: latestPagination,
    open_count,
    types,
    summary,
}: Heptapod.Data.Ui.IncidentsIndexPageData) {
    const { t } = useTranslation();
    const format = useFormat();
    useLiveReload(
        ['state.changed'],
        ['incidents', 'incidents_pagination', 'open_count', 'summary'],
    );
    // The Open count describes the rows: it waits with them behind "N new changes".
    const page = useMemo(
        () => ({ ...latestPagination, open_count }),
        [latestPagination, open_count],
    );
    const buffered = useBufferedPage(incidents, page, (row) => row.key);
    const incidents_pagination = buffered.pagination;
    const sortColumns = useIncidentSortColumns();
    const values = filterValues(filters);
    const apply = (changes: Record<string, string | null>, nextSort = sort) =>
        router.get(
            incidentsIndex.url(),
            {
                filter: Object.fromEntries(
                    Object.entries({ ...values, ...changes }).filter(
                        ([key, value]) =>
                            value &&
                            !(
                                key === 'status' &&
                                value === filters.status?.default
                            ),
                    ),
                ),
                sort: nextSort,
            },
            { preserveState: true, preserveScroll: true },
        );
    const activeFilter = Object.fromEntries(
        Object.entries(values).filter(([, value]) => value),
    );
    const unfiltered = { status: 'all', period: 'all' };
    const exportScopes: ExportScope[] = [
        ...(incidents_pagination.last_page > 1
            ? [
                  {
                      key: 'page',
                      label: t('export.scope.page', {
                          count: incidents.length,
                      }),
                      count: incidents.length,
                      url: (format: Heptapod.Enums.ExportFormat) =>
                          exportIncidents.url(format, {
                              query: {
                                  filter: activeFilter,
                                  sort,
                                  page: incidents_pagination.current_page,
                                  per_page: incidents_pagination.per_page,
                              },
                          }),
                  },
              ]
            : []),
        {
            key: 'matching',
            label: t('export.scope.matching_incidents', {
                count: incidents_pagination.total,
            }),
            count: incidents_pagination.total,
            csvLimited: true,
            url: (format) =>
                exportIncidents.url(format, {
                    query: { filter: activeFilter, sort },
                }),
        },
        // Every filter at its widest value already exports every incident.
        ...(Object.entries(activeFilter).some(
            ([key, value]) =>
                value !== unfiltered[key as keyof typeof unfiltered],
        )
            ? [
                  {
                      key: 'unfiltered',
                      label: t('export.scope.every_incident'),
                      url: (format: Heptapod.Enums.ExportFormat) =>
                          exportIncidents.url(format, {
                              query: { filter: unfiltered, sort },
                          }),
                  },
              ]
            : []),
    ];
    const stats = t(
        '30 days: {{count}} site incidents · {{duration}} total · median {{median}}',
        {
            count: summary.count,
            formattedCount: format.number(summary.count),
            duration: format.duration(summary.total_duration_seconds),
            median:
                summary.median_duration_seconds === null
                    ? '—'
                    : format.duration(summary.median_duration_seconds),
        },
    );
    return (
        <PageContainer>
            <Head title={t('Incidents')} />
            <PageHeader
                title={t('Incidents')}
                // The 30-day record is the header's one line, like the Sites meta line.
                description={stats}
                actions={
                    <ExportButton
                        kind="incidents"
                        variant="default"
                        size="default"
                        scopes={exportScopes}
                    />
                }
            />
            <ListFilterBar
                filters={filters}
                sources={{
                    clients: { kind: 'clients', scope: { browse: true } },
                }}
                count={incidents_pagination.open_count}
                onChange={(changes) => apply(changes)}
                onClearFilters={() =>
                    router.get(incidentsIndex.url(), { sort })
                }
                sort={
                    <ListSortSelect
                        columns={Object.values(sortColumns)}
                        sort={sort}
                        onSort={(nextSort) => apply({}, nextSort)}
                        breakpoint="xl"
                    />
                }
            />
            <PendingChanges
                count={buffered.pendingCount}
                apply={buffered.apply}
            />
            <IncidentsTable
                rows={buffered.rows}
                siteOnly={types.length === 1 && types[0] === 'site'}
                empty={
                    <EmptyState
                        icon={Siren}
                        title={t('No incidents in the last 30 days')}
                        // Unfiltered, `types` holds every kind the viewer can see.
                        description={t(
                            types.includes('server')
                                ? 'incidents.empty.with_servers'
                                : types.includes('system')
                                  ? 'incidents.empty.with_system'
                                  : 'An incident opens here when a site is down or a check fails.',
                        )}
                        filtered={{
                            active: filtersActive(filters),
                            title: t('No matching incidents'),
                            description: t(
                                'Clear filters to see the last 30 days.',
                            ),
                        }}
                    />
                }
                count={t('{{count}} incidents', {
                    count: incidents_pagination.total,
                    formattedCount: format.number(incidents_pagination.total),
                })}
                pagination={incidents_pagination}
                sort={sort}
                onSort={(nextSort) => apply({}, nextSort)}
            />
        </PageContainer>
    );
}
