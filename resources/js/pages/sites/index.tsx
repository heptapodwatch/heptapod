import {
    filterDefaults,
    filterValues,
    filtersActive,
    ListFilterBar,
    withFilterValues,
} from '@/components/list-filter-bar';
import {
    useLiveSearch,
    type LiveSearchVisitOptions,
} from '@/hooks/use-live-search';
import { PageHeader } from '@/components/page-header';
import { PageContainer } from '@/components/page-container';
import { Head, router } from '@inertiajs/react';
import { Link } from '@/components/link';
import { useLiveReload } from '@/hooks/use-live';
import { useBufferedPage } from '@/hooks/use-buffered-changes';
import { useFlip } from '@/hooks/use-flip';
import { PendingChanges } from '@/components/pending-changes';
import { Globe, Plus } from 'lucide-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { ListSortSelect } from '@/components/list-table';
import { SitesTable, useSiteSortColumns } from '@/components/sites-table';
import { listResponsePoints } from '@/components/monitoring';
import { EmptyState } from '@/components/empty-state';
import { Button } from '@/components/ui/button';
import { useFormat } from '@/hooks/use-format';
import { SeverityBadge } from '@/components/security-advisory-list';
import { index as sitesIndex, create as sitesCreate } from '@/routes/sites';

export default function SitesIndex({
    sites,
    sites_history,
    clients,
    tags,
    summary,
    can_create,
    filters,
    sort: currentSort,
    sites_pagination,
    tiles,
    advisory_packages,
    more_advisory_packages,
    site_deploys,
}: Heptapod.Data.Ui.SitesIndexPageData) {
    useLiveReload(
        ['state.changed'],
        [
            'sites',
            'sites_history',
            'sites_pagination',
            'summary',
            'clients',
            'tags',
            'tiles',
            'advisory_packages',
            'more_advisory_packages',
            'site_deploys',
        ],
    );
    const { t } = useTranslation();
    const format = useFormat();
    const sortColumns = useSiteSortColumns();
    const { search, changeSearch, cancelPendingSearch } = useLiveSearch(
        filters.search?.value ?? '',
        (search, options) => visit({ search }, currentSort, options),
    );
    const draftFilters = withFilterValues(filters, { search: search || null });
    const hasFilters = filtersActive(draftFilters);
    const packageOptions = advisory_packages.map((item) => ({
        value: `package:${item.package}`,
        label: item.package,
        secondary: t('{{count}} sites', {
            count: item.sites,
            formattedCount: format.number(item.sites),
        }),
        badge: <SeverityBadge severity={item.severity} />,
        group: t('Packages'),
    }));
    const tagOptions = tags.map((tag) => ({
        value: `tag:${tag.name}`,
        label: tag.name,
    }));
    const visit = (
        changes: Record<string, string | null>,
        sort = currentSort,
        searchOptions: LiveSearchVisitOptions = {},
    ) => {
        cancelPendingSearch();
        const current = { ...filterValues(draftFilters), ...changes };
        router.get(
            sitesIndex.url(),
            {
                filter: Object.fromEntries(
                    Object.entries(current).filter(([, value]) => value),
                ),
                sort,
            },
            {
                ...searchOptions,
                only: [
                    'sites',
                    'sites_history',
                    'site_deploys',
                    'sites_pagination',
                    'filters',
                    'sort',
                ],
                preserveState: true,
                preserveScroll: true,
            },
        );
    };
    const addSiteAction = can_create ? (
        <Button asChild>
            <Link href={sitesCreate.url()} data-shortcut-create>
                <Plus />
                {t('Add site')}
            </Link>
        </Button>
    ) : null;
    return (
        <>
            <Head title={t('Sites')} />
            <PageContainer>
                {/* The inventory: what needs attention, and why, is on Status. */}
                <PageHeader
                    title={t('Sites')}
                    description={
                        tiles.sites === 0
                            ? t('No sites monitored yet')
                            : t('sites.head.portfolio', {
                                  sites: t('{{count}} sites', {
                                      count: tiles.sites,
                                      formattedCount: format.number(
                                          tiles.sites,
                                      ),
                                  }),
                                  clients: t('{{count}} clients', {
                                      count: summary.clients,
                                      formattedCount: format.number(
                                          summary.clients,
                                      ),
                                  }),
                              })
                    }
                    actions={addSiteAction}
                />
                {/* A truly empty inventory shows only its EmptyState; with a filter set the bar stays so it can be cleared. */}
                {(tiles.sites > 0 || hasFilters) && (
                    <div className="flex flex-col gap-6">
                        <ListFilterBar
                            filters={draftFilters}
                            sources={{
                                clients: {
                                    kind: 'clients',
                                    scope: { browse: true },
                                },
                                tags: tagOptions,
                                advisories: [
                                    {
                                        value: 'any:1',
                                        label: t('With advisories'),
                                    },
                                    ...packageOptions,
                                ],
                            }}
                            optionNotices={
                                more_advisory_packages
                                    ? {
                                          advisories: t(
                                              'Showing the 100 most severe packages',
                                          ),
                                      }
                                    : undefined
                            }
                            onChange={(changes) =>
                                Object.hasOwn(changes, 'search')
                                    ? changeSearch(changes.search ?? '')
                                    : visit(changes)
                            }
                            onClearFilters={() =>
                                visit(filterDefaults(filters))
                            }
                            sort={
                                <ListSortSelect
                                    // Deploys 30d sorts only while its column shows: a listed site deployed lately.
                                    columns={Object.values(sortColumns).filter(
                                        (column) =>
                                            column.sort.key !== 'deploys' ||
                                            site_deploys.length > 0,
                                    )}
                                    sort={currentSort}
                                    onSort={(sort) => visit({}, sort)}
                                />
                            }
                        />
                    </div>
                )}
                <SitesList
                    sites={sites}
                    history={sites_history}
                    deploys={site_deploys}
                    clients={clients}
                    pagination={sites_pagination}
                    hasFilters={hasFilters}
                    canCreate={can_create}
                    sort={currentSort}
                    onSort={(sort) => visit({}, sort)}
                />
            </PageContainer>
        </>
    );
}

function SitesList({
    sites,
    history,
    deploys,
    clients,
    pagination: latestPagination,
    hasFilters,
    canCreate,
    sort,
    onSort,
}: {
    sites: Heptapod.Data.Ui.SiteRowData[];
    history: Heptapod.Data.Ui.SiteHistoryData[];
    deploys: Heptapod.Data.Ui.SitesIndexPageData['site_deploys'];
    clients: Heptapod.Data.Ui.ClientData[];
    pagination: Heptapod.Contracts.PaginationData;
    hasFilters: boolean;
    canCreate: boolean;
    sort: string;
    onSort: (sort: string) => void;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    // Merged before buffering, so a held row keeps the history and deploy count it was shown with.
    const rows = useMemo(() => {
        const byId = new Map(history.map((entry) => [entry.site_id, entry]));
        const deployCount = new Map(
            deploys.map((entry) => [entry.site_id, entry.count]),
        );
        return sites.map((site) => {
            const entry = byId.get(site.id);
            return {
                ...site,
                ...(entry && {
                    uptime: entry.uptime,
                    response: listResponsePoints(entry.response),
                }),
                deployCount: deployCount.get(site.id),
            };
        });
    }, [sites, history, deploys]);
    const buffered = useBufferedPage(
        rows,
        latestPagination,
        (site) => site.id,
        {
            ownResponseProp: 'sites',
        },
    );
    const pagination = buffered.pagination;
    // From the buffered rows, so a held row keeps the count it was shown with.
    const deployCounts = useMemo(
        () =>
            new Map(
                buffered.rows.flatMap((site) =>
                    site.deployCount === undefined
                        ? []
                        : [[site.id, site.deployCount] as const],
                ),
            ),
        [buffered.rows],
    );
    // Reorders, additions and removals wait behind "N new changes"; applying them moves the rows by FLIP.
    const { ref: rowsRef, flip } = useFlip<HTMLDivElement>();
    return (
        <>
            <PendingChanges
                count={buffered.pendingCount}
                apply={() => flip(buffered.apply)}
            />
            <SitesTable
                ref={rowsRef}
                sites={buffered.rows}
                deploys={deployCounts}
                clients={clients}
                // Status lists what needs attention with its reason; this list is the inventory with every other column.
                whyByDefault={false}
                sort={sort}
                onSort={onSort}
                empty={
                    <EmptyState
                        icon={Globe}
                        title={t('No sites monitored yet')}
                        description={t('Add a site to start monitoring.')}
                        action={
                            canCreate && (
                                <Button asChild>
                                    <Link href={sitesCreate.url()}>
                                        <Plus />
                                        {t('Add site')}
                                    </Link>
                                </Button>
                            )
                        }
                        filtered={{
                            active: hasFilters,
                            title: t('No matching sites'),
                            description: t('Clear filters to see all sites.'),
                        }}
                    />
                }
                count={t('{{count}} sites', {
                    count: pagination.total,
                    formattedCount: format.number(pagination.total),
                })}
                pagination={pagination}
            />
        </>
    );
}
