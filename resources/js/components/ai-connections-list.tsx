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
import { TooltipHint, TruncatedText } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ListHeader, ListRow } from '@/components/ui/table';
import { useFormat } from '@/hooks/use-format';
import { httpErrorMessage, useHttpRequest } from '@/hooks/use-http-request';
import { end } from '@/routes/settings/instance/ai-connections';

type Page = Heptapod.Data.Ui.InstancePageData;
type Connection = Page['connections'][number];

const columns = 'minmax(0,1fr) minmax(0,1.2fr) 9.5rem 5rem';
const listProps = ['connections', 'connections_pagination'];

/** Who connected which AI app to which clients; an Owner ends any of them. */
export function AiConnectionsList({
    connections,
    pagination,
    enabled,
}: {
    connections: Page['connections'];
    pagination: Page['connections_pagination'];
    /** The saved switch: off, every connection is stopped but kept. */
    enabled: boolean;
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
            <SectionHeading id={headingId} level={3}>
                {t('instance.ai_connections.connections')}
            </SectionHeading>
            {ended && (
                <p role="status" className="text-sm">
                    {t('api_tokens.connection.revoked')}
                </p>
            )}
            {connections.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('instance.ai_connections.none')}
                </p>
            ) : (
                <>
                    <div className="@container/table overflow-hidden rounded-lg border">
                        <ListHeader columns={columns} from="2xl">
                            <span>
                                {t('instance.ai_connections.person_app')}
                            </span>
                            <span>
                                {t('instance.ai_connections.clients_access')}
                            </span>
                            <span>{t('Last used')}</span>
                            <span />
                        </ListHeader>
                        {connections.map((connection) => (
                            <ListRow
                                as="article"
                                key={connection.id}
                                columns={columns}
                                from="2xl"
                                className="grid-cols-[minmax(0,1fr)_auto] gap-y-2 @2xl/table:items-center"
                            >
                                <div className="min-w-0">
                                    <TooltipHint
                                        label={t('Person')}
                                        content={`${connection.person} · ${connection.email}`}
                                    >
                                        <p className="truncate text-cell font-medium">
                                            {connection.person}
                                        </p>
                                    </TooltipHint>
                                    <TooltipHint
                                        content={`${connection.app} · ${t('api_tokens.connection.hint')}`}
                                    >
                                        <p className="truncate text-cell text-muted-foreground">
                                            {connection.app}
                                        </p>
                                    </TooltipHint>
                                </div>
                                <div className="col-span-2 flex min-w-0 flex-wrap items-center gap-1.5 @2xl/table:col-span-1">
                                    <ConnectionClients
                                        clients={connection.clients}
                                    />
                                    <TooltipHint
                                        content={connection.abilities.join(
                                            ', ',
                                        )}
                                    >
                                        <Badge className="font-normal">
                                            {t(
                                                connection.abilities.every(
                                                    (ability) =>
                                                        ability.endsWith(
                                                            ':read',
                                                        ),
                                                )
                                                    ? 'instance.ai_connections.read'
                                                    : 'instance.ai_connections.write',
                                            )}
                                        </Badge>
                                    </TooltipHint>
                                    {!enabled && (
                                        <TooltipHint
                                            content={t(
                                                'instance.ai_connections.stopped_hint',
                                            )}
                                        >
                                            <Badge className="font-normal text-status-warn">
                                                {t(
                                                    'instance.ai_connections.stopped',
                                                )}
                                            </Badge>
                                        </TooltipHint>
                                    )}
                                </div>
                                <div className="col-span-2 flex min-w-0 flex-wrap gap-x-4 text-xs @2xl/table:col-span-1 @2xl/table:block">
                                    <p className="@2xl/table:text-cell">
                                        {connection.last_used_at === null ? (
                                            <span className="text-muted-foreground">
                                                {t('Never used')}
                                            </span>
                                        ) : (
                                            <>
                                                <span className="text-muted-foreground @2xl/table:hidden">
                                                    {t('Last used')}{' '}
                                                </span>
                                                <AbsoluteTime
                                                    value={
                                                        connection.last_used_at
                                                    }
                                                    mode="calendarDate"
                                                    label={t('Last used')}
                                                />
                                            </>
                                        )}
                                    </p>
                                    <p className="text-muted-foreground">
                                        {t('instance.ai_connections.connected')}{' '}
                                        <AbsoluteTime
                                            value={connection.connected_at}
                                            mode="calendarDate"
                                            label={t(
                                                'instance.ai_connections.connected',
                                            )}
                                        />
                                    </p>
                                </div>
                                <Button
                                    type="button"
                                    data-test="end-ai-connection"
                                    variant="ghost"
                                    className="col-start-2 row-start-1 justify-self-end @2xl/table:col-start-auto @2xl/table:row-start-auto"
                                    onClick={() => {
                                        setEnding(connection);
                                        setError(null);
                                        setEnded(false);
                                    }}
                                >
                                    {t('api_tokens.connection.end')}
                                </Button>
                            </ListRow>
                        ))}
                    </div>
                    <ListFooter
                        count={t('instance.ai_connections.count', {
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
                title={t('api_tokens.connection.revoke_title')}
                description={t('api_tokens.connection.revoke_description', {
                    name: ending && `${ending.app} (${ending.person})`,
                })}
                confirmLabel={t('api_tokens.connection.revoke')}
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
