import { router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { ActionNoteSlot } from '@/components/action-note-slot';
import { ClientMark } from '@/components/client-mark';
import { ConfirmDialog } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { ListFooter } from '@/components/list-footer';
import { SectionHeading } from '@/components/section-heading';
import { SegmentedControl } from '@/components/segmented-control';
import { TooltipHint, TruncatedText } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ListHeader, ListRow } from '@/components/ui/table';
import { useFormat } from '@/hooks/use-format';
import { httpErrorMessage, useHttpRequest } from '@/hooks/use-http-request';
import { edit, end } from '@/routes/settings/ai-apps';

type Page = Heptapod.Data.Ui.AiAppsPageData;
type Connection = Page['connections'][number];

const columns = 'minmax(0,1.3fr) minmax(0,1fr) 7.5rem 7rem 7rem 5.5rem';
const listProps = ['everyone', 'connections', 'connections_pagination'];

/** The viewer's connected AI apps, or for an Owner everyone's; whoever sees a connection here may end it. */
export function AiConnectionsList({
    connections,
    pagination,
    everyone,
    enabled,
    unusedDays,
    canShowEveryone,
}: {
    connections: Page['connections'];
    pagination: Page['connections_pagination'];
    /** An Owner's view of the whole team; otherwise the viewer's own. */
    everyone: boolean;
    /** The saved switch: off, every connection is stopped but kept. */
    enabled: boolean;
    unusedDays: number;
    canShowEveryone: boolean;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const request = useHttpRequest<Record<string, never>, null>();
    const [ending, setEnding] = useState<Connection | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [ended, setEnded] = useState(false);
    const errorId = useId();
    const headingId = useId();
    const refresh = () =>
        new Promise<void>((resolve) => {
            router.reload({ only: listProps, onFinish: () => resolve() });
        });
    const endConnection = async () => {
        if (!ending) throw new Error('No AI connection selected.');
        setError(null);
        try {
            await request.delete(end.url(ending.id));
        } catch (failure: unknown) {
            setError(httpErrorMessage(failure, t));
            await refresh();
            return false;
        }
        await refresh();
        setEnded(true);
        return true;
    };
    return (
        <section aria-labelledby={headingId} className="space-y-3">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="space-y-1">
                    <SectionHeading id={headingId}>
                        {t('ai_apps.connections.title')}
                    </SectionHeading>
                    <p className="text-sm text-muted-foreground">
                        {enabled || connections.length === 0
                            ? t('ai_apps.connections.lifetime', {
                                  days: unusedDays,
                              })
                            : t('ai_apps.connections.stopped')}
                    </p>
                </div>
                {canShowEveryone && (
                    <SegmentedControl
                        label={t('ai_apps.connections.show')}
                        value={everyone ? 'everyone' : 'mine'}
                        onValueChange={(next) => {
                            setEnded(false);
                            router.get(
                                edit.url(),
                                next === 'everyone' ? { show: next } : {},
                                {
                                    only: listProps,
                                    preserveState: true,
                                    preserveScroll: true,
                                },
                            );
                        }}
                        options={[
                            {
                                value: 'mine',
                                label: t('ai_apps.connections.mine'),
                            },
                            {
                                value: 'everyone',
                                label: t('ai_apps.connections.everyone'),
                            },
                        ]}
                    />
                )}
            </div>
            {ended && (
                <p role="status" className="text-sm">
                    {t('ai_apps.connections.ended')}
                </p>
            )}
            {connections.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        everyone
                            ? 'ai_apps.connections.none_everyone'
                            : 'ai_apps.connections.none_mine',
                    )}
                </p>
            ) : (
                <>
                    <div className="@container/table overflow-hidden rounded-lg border">
                        <ListHeader
                            columns={columns}
                            from="3xl"
                            className="@3xl/table:gap-x-3"
                        >
                            {[
                                everyone
                                    ? 'ai_apps.connections.app_person'
                                    : 'ai_apps.connections.app',
                                'Clients',
                                'ai_apps.connections.access',
                                'Last used',
                                'ai_apps.connections.connected',
                            ].map((label) => (
                                <span key={label} className="truncate">
                                    {t(label)}
                                </span>
                            ))}
                            <span />
                        </ListHeader>
                        {connections.map((connection) => (
                            <ConnectionRow
                                key={connection.id}
                                connection={connection}
                                withPerson={everyone}
                                onEnd={() => {
                                    setEnding(connection);
                                    setError(null);
                                    setEnded(false);
                                }}
                            />
                        ))}
                    </div>
                    <ListFooter
                        count={t('ai_apps.connections.count', {
                            count: pagination.total,
                            formattedCount: format.number(pagination.total),
                        })}
                        pagination={pagination}
                        only={listProps}
                    />
                </>
            )}
            <ConfirmDialog
                open={ending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEnding(null);
                        setError(null);
                    }
                }}
                destructive
                title={t('ai_apps.connections.end_title')}
                description={t('ai_apps.connections.end_description', {
                    name:
                        ending &&
                        (everyone
                            ? `${ending.app} (${ending.person})`
                            : ending.app),
                })}
                confirmLabel={t('ai_apps.connections.end_confirm')}
                confirmTestId="confirm-end-ai-connection"
                confirmDescribedBy={error ? errorId : undefined}
                onConfirm={endConnection}
            >
                <ActionNoteSlot id={errorId}>
                    {error && <InputError message={error} />}
                </ActionNoteSlot>
            </ConfirmDialog>
        </section>
    );
}

function ConnectionRow({
    connection,
    withPerson,
    onEnd,
}: {
    connection: Connection;
    withPerson: boolean;
    onEnd: () => void;
}) {
    const { t } = useTranslation();
    const readOnly = connection.abilities.every((ability) =>
        ability.endsWith(':read'),
    );
    const date = (value: string, label: string) => (
        <AbsoluteTime
            value={value}
            mode="calendarDate"
            label={t(label)}
            className="whitespace-nowrap"
        />
    );
    const cells = [
        {
            label: 'Clients',
            value: <ConnectionClients clients={connection.clients} />,
        },
        {
            label: 'ai_apps.connections.access',
            value: (
                <TooltipHint content={connection.abilities.join(', ')}>
                    <Badge className="font-normal">
                        {t(
                            readOnly
                                ? 'oauth.access.read'
                                : 'oauth.access.write',
                        )}
                    </Badge>
                </TooltipHint>
            ),
        },
        {
            label: 'Last used',
            value:
                connection.last_used_at === null ? (
                    <span className="text-muted-foreground">
                        {t('Never used')}
                    </span>
                ) : (
                    date(connection.last_used_at, 'Last used')
                ),
        },
        {
            label: 'ai_apps.connections.connected',
            value: date(
                connection.connected_at,
                'ai_apps.connections.connected',
            ),
        },
    ];
    return (
        <ListRow
            as="article"
            columns={columns}
            from="3xl"
            className="gap-y-2 @3xl/table:items-center @3xl/table:gap-x-3"
        >
            <div className="min-w-0">
                <TooltipHint
                    content={`${connection.app} · ${t('ai_apps.connections.name_hint')}`}
                >
                    <SectionHeading level={3} className="truncate">
                        {connection.app}
                    </SectionHeading>
                </TooltipHint>
                {withPerson && (
                    <TooltipHint
                        content={`${connection.person} · ${connection.email}`}
                    >
                        <p className="truncate text-cell text-muted-foreground">
                            {connection.person}
                        </p>
                    </TooltipHint>
                )}
            </div>
            {cells.map(({ label, value }) => (
                <div
                    key={label}
                    className="flex min-w-0 items-center justify-between gap-3 text-cell @3xl/table:block"
                >
                    <span className="shrink-0 text-xs text-muted-foreground @3xl/table:hidden">
                        {t(label)}
                    </span>
                    <div className="flex min-w-0 flex-wrap justify-end gap-1.5 @3xl/table:justify-start">
                        {value}
                    </div>
                </div>
            ))}
            <Button
                type="button"
                data-test="end-ai-connection"
                variant="ghost"
                className="justify-self-end"
                onClick={onEnd}
            >
                {t('ai_apps.connections.end')}
            </Button>
        </ListRow>
    );
}

function ConnectionClients({ clients }: { clients: Connection['clients'] }) {
    const { t } = useTranslation();
    if (clients === null)
        return <Badge className="font-normal">{t('All clients')}</Badge>;
    if (clients.length === 0)
        return <Badge className="font-normal">{t('No clients')}</Badge>;
    return clients.map((client) => {
        const name = client.archived
            ? `${client.name} · ${t('Archived')}`
            : client.name;
        return (
            <Badge
                key={client.id}
                className="max-w-full shrink gap-1.5 py-0.5 pl-1 font-normal"
            >
                <ClientMark client={client} small />
                <TruncatedText content={name}>
                    <span className="truncate">{name}</span>
                </TruncatedText>
            </Badge>
        );
    });
}
