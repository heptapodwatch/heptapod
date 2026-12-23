import { router } from '@inertiajs/react';
import { Fragment, type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import InputError from '@/components/input-error';
import { StatusBadge } from '@/components/monitoring';
import { RowActions } from '@/components/row-actions';
import { settingsOf } from '@/components/server-manage';
import { serviceName } from '@/components/server-values';
import { TextLink } from '@/components/text-link';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { ListRow } from '@/components/ui/table';
import { useFormat } from '@/hooks/use-format';
import { index as incidentsIndex } from '@/routes/incidents';
import { update } from '@/routes/servers';
import type { SiteState } from '@/types/monitoring';

type ServerRow = Heptapod.Addons.Servers.Data.ServerRowData;
type Service = Heptapod.Addons.Servers.Data.ServerServiceData;

/** MaxServices in EvaluateServerIssues: a full list may leave some out. */
const maxReported = 16;

/** Failed colour only with an open issue or a lasting failure; an ignored service is quiet whatever its state. */
function badge(service: Service): { state: SiteState; label: string } {
    const words = 'servers.services.state.';
    const alerting = service.issue_opened_at !== null;
    const own: { state: SiteState; label: string } =
        service.state === null
            ? { state: 'pending', label: `${words}unknown` }
            : service.state === 'restarting' && !alerting
              ? { state: 'warning', label: `${words}restarted` }
              : {
                    state:
                        service.state === 'failed_once' ? 'warning' : 'failed',
                    label: `${words}${service.state}`,
                };
    return service.ignored ? { ...own, state: 'disabled' } : own;
}

function ServiceFacts({
    server,
    service,
}: {
    server: ServerRow;
    service: Service;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const facts: ReactNode[] = [
        service.since !== null && (
            <>
                {t('servers.services.since')}{' '}
                <AbsoluteTime value={service.since} />
            </>
        ),
        service.restarts > 0 &&
            t('servers.services.restarts', {
                count: service.restarts,
                formattedCount: format.number(service.restarts),
            }),
        service.timer && t('servers.services.timer'),
        service.issue_opened_at !== null && (
            <TextLink
                href={incidentsIndex.url({
                    query: {
                        'filter[server_id]': server.id,
                        'filter[period]': 'all',
                    },
                })}
            >
                {t('servers.services.issue')}
            </TextLink>
        ),
    ].filter(Boolean);
    return (
        <p className="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
            {facts.map((fact, index) => (
                <Fragment key={index}>
                    {index > 0 && <span aria-hidden>·</span>}
                    <span>{fact}</span>
                </Fragment>
            ))}
        </p>
    );
}

/**
 * The server page's Services: only what the agent reports as failed or restarting, plus the ignored services. It never
 * claims how many services are fine, because the agent does not say.
 */
export function ServerServicesCard({
    server,
    services,
    upgrade,
}: {
    server: ServerRow;
    services: Service[];
    /** The install command, shown while the services are unknown; null when no agent release is known. */
    upgrade: ReactNode;
}) {
    const { t } = useTranslation();
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string>();
    const reported = server.values?.services ?? null;
    const setIgnored = (ignored: string[]) =>
        router.patch(
            update.url(server.id),
            { ...settingsOf(server), ignored_services: ignored },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => setError(undefined),
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );
    const notes = [
        server.state === 'no_report' && t('servers.services.no_report'),
        reported === null && t('servers.services.unknown'),
        reported?.length === 0 && t('servers.services.none'),
        reported?.length === maxReported && t('servers.services.limited'),
    ].filter((note) => note !== false);
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('servers.services.title')}</CardTitle>
                <CardDescription>
                    {t('servers.services.section_description')}
                </CardDescription>
            </CardHeader>
            {(notes.length > 0 || error !== undefined) && (
                <CardContent className="space-y-3">
                    {notes.map((note) => (
                        <p key={note} className="text-sm">
                            {note}
                        </p>
                    ))}
                    {reported === null && upgrade}
                    <InputError message={error} />
                </CardContent>
            )}
            {services.length > 0 && (
                <ul>
                    {services.map((service) => (
                        <li key={service.unit}>
                            <ListRow className="grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3">
                                <div className="min-w-0 space-y-1">
                                    <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <span className="font-mono text-sm break-all">
                                            {serviceName(service.unit)}
                                        </span>
                                        <StatusBadge {...badge(service)} />
                                    </p>
                                    <ServiceFacts
                                        server={server}
                                        service={service}
                                    />
                                    {(service.ignored ||
                                        service.state === 'failed_once') && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                service.ignored
                                                    ? 'servers.services.is_ignored'
                                                    : 'servers.services.waiting',
                                            )}
                                        </p>
                                    )}
                                </div>
                                <RowActions
                                    label={serviceName(service.unit)}
                                    actions={[
                                        {
                                            label: t(
                                                service.ignored
                                                    ? 'servers.services.unignore'
                                                    : 'servers.services.ignore',
                                            ),
                                            disabled: saving,
                                            onSelect: () =>
                                                setIgnored(
                                                    service.ignored
                                                        ? server.ignored_services.filter(
                                                              (unit) =>
                                                                  unit !==
                                                                  service.unit,
                                                          )
                                                        : [
                                                              ...server.ignored_services,
                                                              service.unit,
                                                          ],
                                                ),
                                        },
                                    ]}
                                />
                            </ListRow>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}
