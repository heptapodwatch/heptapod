import { IncidentsTable } from '@/components/incidents-table';
import { TextLink } from '@/components/text-link';
import { PageHeader } from '@/components/page-header';
import { SectionHeading } from '@/components/section-heading';
import { StatTile } from '@/components/stat-tile';
import { PageContainer } from '@/components/page-container';
import { Head, router } from '@inertiajs/react';
import { Plus, Siren } from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { Link } from '@/components/link';
import { isCoalescedStateChange, useLiveReload } from '@/hooks/use-live';
import {
    useBufferedChanges,
    useBufferedPage,
} from '@/hooks/use-buffered-changes';
import { PendingChanges } from '@/components/pending-changes';
import { useTranslation } from 'react-i18next';
import { SitesTable, useSiteSortColumns } from '@/components/sites-table';
import { ListSortSelect } from '@/components/list-table';
import { ClientHeader } from '@/components/client-header';
import { ContentState } from '@/components/monitoring';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ClientMessagesList } from '@/components/client-messages-list';
import { useFormat } from '@/hooks/use-format';
import { create as siteCreate } from '@/routes/sites';
import { index as incidentsIndex } from '@/routes/incidents';
import { show as clientShow } from '@/routes/clients';
import 'virtual:page-catalog/client-messages';

export default function ClientDetail({
    client,
    summary,
    sites,
    sites_pagination: latestSitesPagination,
    sort,
    incidents,
    can_manage,
}: Heptapod.Data.Ui.ClientDetailPageData) {
    const { t } = useTranslation();
    const format = useFormat();

    useLiveReload(
        ['state.changed'],
        ['client', 'summary', 'sites', 'sites_pagination', 'incidents'],
        (signal) =>
            signal.ids.client === client.id || isCoalescedStateChange(signal),
    );
    const bufferedSites = useBufferedPage(
        sites,
        latestSitesPagination,
        (site) => site.id,
    );
    const sites_pagination = bufferedSites.pagination;
    const bufferedIncidents = useBufferedChanges(incidents, (row) => row.key);
    const siteSortColumns = useSiteSortColumns();
    const sortSites = (next: string) =>
        router.get(
            clientShow.url(client.id),
            { sort: next },
            {
                only: ['sites', 'sites_pagination', 'sort'],
                preserveState: true,
                preserveScroll: true,
            },
        );
    return (
        <>
            <Head title={client.name} />
            <PageContainer>
                <ClientHeader client={client} canManage={can_manage} />
                <>
                    <PageHeader
                        headingLevel={2}
                        title={t('Sites')}
                        description={t(
                            client.is_internal
                                ? 'pages.client.internal_description'
                                : 'pages.client.description',
                        )}
                        actions={
                            <>
                                {can_manage && (
                                    <div className="flex gap-2">
                                        {!client.archived_at && (
                                            <Button asChild>
                                                <Link
                                                    href={siteCreate.url({
                                                        query: {
                                                            client_id:
                                                                client.id,
                                                        },
                                                    })}
                                                >
                                                    <Plus />
                                                    {t('Add site')}
                                                </Link>
                                            </Button>
                                        )}
                                    </div>
                                )}
                            </>
                        }
                    />
                    <Card>
                        <CardContent className="grid grid-cols-2 gap-3 @xl/content:grid-cols-4">
                            {(
                                [
                                    ['Sites monitored', summary.sites],
                                    ['Currently down', summary.down],
                                    ['Open incidents', summary.open_incidents],
                                ] as const
                            ).map(([label, count]) => (
                                <StatTile
                                    key={label}
                                    label={t(label)}
                                    value={format.number(count)}
                                />
                            ))}
                            <StatTile
                                label={t('30-day uptime')}
                                value={
                                    summary.uptime === null
                                        ? '—'
                                        : format.uptimePercentage(
                                              summary.uptime,
                                          )
                                }
                            />
                        </CardContent>
                    </Card>
                </>
                <div className="space-y-3">
                    <PendingChanges
                        count={bufferedSites.pendingCount}
                        apply={bufferedSites.apply}
                    />
                    {/* No FilterBar here: the Sort for the cards stands above them. */}
                    {bufferedSites.rows.length > 0 && (
                        <div className="@container/list">
                            <ListSortSelect
                                columns={[
                                    siteSortColumns.state,
                                    siteSortColumns.name,
                                    siteSortColumns.uptime,
                                ]}
                                sort={sort}
                                onSort={sortSites}
                            />
                        </div>
                    )}
                    <SitesTable
                        sites={bufferedSites.rows}
                        clients={[client]}
                        showClient={false}
                        attention
                        sortsUptime
                        sort={sort}
                        onSort={sortSites}
                        empty={
                            <ContentState
                                state="empty"
                                title={
                                    client.archived_at
                                        ? 'No sites for this client.'
                                        : 'Start monitoring your first site'
                                }
                                description={
                                    client.archived_at
                                        ? 'Archived clients keep site history.'
                                        : 'Add a URL to begin collecting results.'
                                }
                            />
                        }
                        count={t('{{count}} sites', {
                            count: sites_pagination.total,
                            formattedCount: format.number(
                                sites_pagination.total,
                            ),
                        })}
                        pagination={sites_pagination}
                    />
                </div>
                <div id="incidents" className="scroll-mt-6 space-y-3">
                    <SectionHeading>{t('Incidents')}</SectionHeading>
                    <PendingChanges
                        count={bufferedIncidents.pendingCount}
                        apply={bufferedIncidents.apply}
                    />
                    <IncidentsTable
                        rows={bufferedIncidents.rows}
                        scope="client"
                        siteOnly
                        empty={
                            <EmptyState
                                icon={Siren}
                                title={t('No incidents for this client.')}
                                description={t(
                                    'Incident activity will appear here when a check fails.',
                                )}
                            />
                        }
                        count={t('preview.latest_incidents', {
                            count: bufferedIncidents.rows.length,
                            formattedCount: format.number(
                                bufferedIncidents.rows.length,
                            ),
                        })}
                        footerExtra={
                            <TextLink
                                href={incidentsIndex.url({
                                    query: {
                                        'filter[client_id]': client.id,
                                        'filter[status]': 'all',
                                        'filter[period]': 'all',
                                    },
                                })}
                            >
                                {t('preview.all_client_incidents')}
                            </TextLink>
                        }
                    />
                </div>
                {/* No client holds the sites without a customer: there is no one to write to. */}
                {!client.is_internal && (
                    <div id="messages" className="scroll-mt-6 space-y-3">
                        <SectionHeading>
                            {t('client_messages.tab')}
                        </SectionHeading>
                        <ClientMessagesList client={client} />
                    </div>
                )}
            </PageContainer>
        </>
    );
}
