import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { ListFooter } from '@/components/list-footer';
import { StatusBadge } from '@/components/monitoring';
import { SectionHeading } from '@/components/section-heading';
import { SummaryList, SummaryRow } from '@/components/summary-row';
import { TextLink } from '@/components/text-link';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { useFormat } from '@/hooks/use-format';
import { checkTypes } from '@/lib/check-types';
import { incidentCauseState } from '@/lib/status';
import { incidentUrl } from '@/lib/incident-url';
import { index as incidentsIndex } from '@/routes/incidents';

/**
 * The newest incidents of a site (with the check each belongs to) or of one check: what broke here before, without
 * leaving the site. Open incidents come first, then the newest. When there are more, the footer says so and leads to the client's full list.
 */
export function IncidentsCard({
    incidents,
    scope,
    siteId,
    clientId,
    currentIncidentId = null,
}: {
    incidents: { rows: Heptapod.Data.Ui.IncidentBriefData[]; more: boolean };
    scope: 'site' | 'check';
    siteId: number;
    clientId: number | null;
    /** The incident the check page shows in its block. */
    currentIncidentId?: number | null;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    if (incidents.rows.length === 0) return null;
    return (
        <Card className="overflow-hidden" data-incidents-card>
            <CardHeader>
                <CardTitle>
                    <SectionHeading>{t('Incidents')}</SectionHeading>
                </CardTitle>
            </CardHeader>
            <SummaryList>
                {incidents.rows.map((incident) => (
                    <SummaryRow
                        key={incident.id}
                        dense
                        href={incidentUrl(siteId, incident)}
                        current={incident.id === currentIncidentId}
                        badge={
                            incident.resolved_at ? (
                                <StatusBadge state="ok" label="Resolved" />
                            ) : (
                                <StatusBadge
                                    state={incidentCauseState(incident)}
                                />
                            )
                        }
                        meta={format.compactDuration(incident.duration_seconds)}
                    >
                        <span className="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-0.5">
                            {scope === 'site' && (
                                <span className="truncate font-medium @md/summary:w-44">
                                    {t(checkTypes[incident.check].label)}
                                </span>
                            )}
                            <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                <AbsoluteTime
                                    value={incident.started_at}
                                    mode="listTime"
                                />
                            </span>
                        </span>
                    </SummaryRow>
                ))}
            </SummaryList>
            {incidents.more && (
                <div className="border-t px-4 py-3">
                    <ListFooter
                        count={t('preview.latest_incidents', {
                            count: incidents.rows.length,
                            formattedCount: format.number(
                                incidents.rows.length,
                            ),
                        })}
                        extra={
                            clientId !== null && (
                                <TextLink
                                    variant="secondary"
                                    href={incidentsIndex.url({
                                        query: {
                                            'filter[client_id]': clientId,
                                            'filter[status]': 'all',
                                            'filter[period]': 'all',
                                        },
                                    })}
                                >
                                    {t('preview.all_client_incidents')}
                                </TextLink>
                            )
                        }
                    />
                </div>
            )}
        </Card>
    );
}
