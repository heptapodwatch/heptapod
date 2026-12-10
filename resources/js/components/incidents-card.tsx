import { ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { rowTargetClass } from '@/components/entity-link';
import { Link } from '@/components/link';
import { ListFooter } from '@/components/list-footer';
import { StatusBadge } from '@/components/monitoring';
import { SectionHeading } from '@/components/section-heading';
import { TextLink } from '@/components/text-link';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { useFormat } from '@/hooks/use-format';
import { checkTypes } from '@/lib/check-types';
import { incidentCauseState } from '@/lib/status';
import { cn } from '@/lib/utils';
import {
    index as incidentsIndex,
    show as incidentShow,
} from '@/routes/incidents';

/**
 * The newest incidents of a site (with the check each belongs to) or of one check: what broke here before, without
 * leaving the site. The open one comes first. When there are more, the footer says so and leads to the client's full list.
 */
export function IncidentsCard({
    incidents,
    scope,
    clientId,
}: {
    incidents: { rows: Heptapod.Data.Ui.IncidentBriefData[]; more: boolean };
    scope: 'site' | 'check';
    clientId: number | null;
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
            <ul className="divide-y divide-border-soft">
                {incidents.rows.map((incident) => (
                    <li key={incident.id}>
                        <Link
                            href={incidentShow.url(incident.id)}
                            prefetch={false}
                            className={cn(
                                rowTargetClass,
                                'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5',
                            )}
                        >
                            <span className="shrink-0 sm:w-28">
                                {incident.resolved_at ? (
                                    <StatusBadge state="ok" label="Resolved" />
                                ) : (
                                    <StatusBadge
                                        state={incidentCauseState(incident)}
                                    />
                                )}
                            </span>
                            {scope === 'site' && (
                                <span className="shrink-0 truncate font-medium sm:w-44">
                                    {t(checkTypes[incident.check].label)}
                                </span>
                            )}
                            <span className="min-w-0 flex-1 basis-32 font-mono text-xs text-muted-foreground tabular-nums">
                                <AbsoluteTime
                                    value={incident.started_at}
                                    mode="listTime"
                                />
                            </span>
                            <span className="shrink-0 font-mono text-xs text-foreground-faint tabular-nums">
                                {format.compactDuration(
                                    incident.duration_seconds,
                                )}
                            </span>
                            <ChevronRight
                                aria-hidden
                                className="size-4 shrink-0 text-muted-foreground"
                            />
                        </Link>
                    </li>
                ))}
            </ul>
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
