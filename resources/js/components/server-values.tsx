import { useTranslation } from 'react-i18next';
import { CopyButton } from '@/components/copy-button';
import { InfoTooltip, TapTooltip } from '@/components/info-tooltip';
import { StatusBadge } from '@/components/monitoring';
import { TruncatedText } from '@/components/truncated-text';
import { useFormat } from '@/hooks/use-format';
import type { SiteState } from '@/types/monitoring';

type ServerRow = Heptapod.Addons.Servers.Data.ServerRowData;
type ServerValues = Heptapod.Addons.Servers.Data.ServerValuesData;
type Thresholds = Heptapod.Addons.Servers.Data.ServerThresholdsData;

const stateBadge: Record<
    Heptapod.Addons.Servers.ServerState,
    { state: SiteState; label: string }
> = {
    awaiting: { state: 'pending', label: 'servers.state.awaiting' },
    reporting: { state: 'ok', label: 'servers.state.reporting' },
    // We could not hear from the server: the Check error shape, never Down.
    no_report: { state: 'check-error', label: 'servers.state.no_report' },
};

/** Whether the server's alerts are snoozed at `now`; it keeps reporting and its issues keep opening. */
export function isServerSnoozed(
    server: Pick<ServerRow, 'snoozed_until'>,
    now: number,
): boolean {
    return (
        server.snoozed_until !== null && Date.parse(server.snoozed_until) > now
    );
}

/** A systemd unit as people read it: without its `.service`. */
export function serviceName(unit: string): string {
    return unit.replace(/\.service$/, '');
}

/** The whole days since a reboot became required, as the Warning names them. */
export function rebootPendingDays(since: string, now: number): number {
    return Math.floor((now - Date.parse(since)) / 86_400_000);
}

/**
 * The server's state: its first open issue by plain name in the Failed colour ("No report" in the Check error shape,
 * never Down), "+N" for more; else a reboot pending for long as a Warning while it reports; else what the instance
 * hears from it. A snoozed server carries the snoozed mark.
 */
export function ServerStateBadge({
    server,
}: {
    // Search results carry no reboot: they show the state without the Warning.
    server: Pick<ServerRow, 'state' | 'snoozed_until'> &
        Partial<Pick<ServerRow, 'reboot_pending_since'>> & {
            issues: Pick<ServerRow['issues'][number], 'kind'>[];
        };
}) {
    const { t } = useTranslation();
    const [issue, ...more] = server.issues;
    const now = Date.now();
    const snoozed = isServerSnoozed(server, now);
    if (
        issue === undefined &&
        server.state === 'reporting' &&
        server.reboot_pending_since
    )
        return (
            <StatusBadge
                state="warning"
                label={t('servers.reboot_pending', {
                    count: rebootPendingDays(server.reboot_pending_since, now),
                })}
                snoozed={snoozed}
            />
        );
    if (issue === undefined)
        return <StatusBadge {...stateBadge[server.state]} snoozed={snoozed} />;
    const name = t(`servers.issue.${issue.kind}`);
    return (
        <StatusBadge
            state={issue.kind === 'no_report' ? 'check-error' : 'failed'}
            label={
                more.length === 0
                    ? name
                    : t('servers.issue.more', { name, count: more.length })
            }
            snoozed={snoozed}
        />
    );
}

/**
 * The server's first reported IP in a quiet pill that copies it, "+N" for the others (listed in the tooltip), and the
 * host name when it says more than the server's name. Nothing before the first report.
 */
export function ServerAddress({
    server,
}: {
    server: Pick<ServerRow, 'name' | 'hostname' | 'ips'>;
}) {
    const { t } = useTranslation();
    const [ip, ...more] = server.ips;
    const hostname =
        server.hostname !== null && server.hostname !== server.name
            ? server.hostname
            : null;
    if (ip === undefined && hostname === null) return null;
    return (
        <span className="flex max-w-full min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1 font-mono text-xs tabular-nums">
            {ip !== undefined && (
                // The whole pill copies; below sm its hit area grows to 40 px without making the pill taller.
                <CopyButton
                    value={ip}
                    iconLabel={t('servers.copy_ip')}
                    variant="outline"
                    size="xs"
                    className="relative min-h-0 min-w-0 rounded-md bg-muted pr-1.5 pl-2 font-mono font-normal text-muted-foreground before:absolute before:inset-x-0 before:top-1/2 before:h-10 before:-translate-y-1/2 has-[>svg]:pl-2 sm:before:hidden"
                >
                    {ip}
                </CopyButton>
            )}
            {more.length > 0 && (
                <TapTooltip
                    content={more.join(', ')}
                    label={t('servers.ips_more_label', {
                        count: more.length,
                        ips: more.join(', '),
                    })}
                    className="relative rounded-sm text-foreground-faint before:absolute before:-inset-x-2 before:top-1/2 before:h-10 before:-translate-y-1/2 hover:text-foreground sm:before:hidden"
                >
                    {t('servers.ips_more', { count: more.length })}
                </TapTooltip>
            )}
            {hostname !== null && (
                <TruncatedText
                    content={hostname}
                    label={t('servers.facts.hostname')}
                >
                    <span className="max-w-full min-w-0 truncate text-foreground-faint">
                        <span className="sr-only">
                            {t('servers.facts.hostname')}:{' '}
                        </span>
                        {hostname}
                    </span>
                </TruncatedText>
            )}
        </span>
    );
}

export function usePercent() {
    const { number } = useFormat();
    return (value: number) =>
        number(value / 100, { style: 'percent', maximumFractionDigits: 0 });
}

export const memoryUsedPercent = (values: ServerValues) =>
    values.memory_total_bytes === 0
        ? 0
        : 100 -
          (100 * values.memory_available_bytes) / values.memory_total_bytes;

/** A mount's own disk threshold, else the server's disk threshold. */
export const diskThreshold = (thresholds: Thresholds, mount: string) =>
    thresholds.mounts.find((custom) => custom.mount === mount)?.percent ??
    thresholds.disk_percent;

/** One line above the list that says what the values and colours mean. */
export function ServerListLegend({
    defaults,
    waitingLine,
}: {
    defaults: Thresholds;
    waitingLine: number;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    return (
        <p className="flex items-center gap-1 text-xs text-muted-foreground">
            {t('servers.list.legend', {
                line: format.number(waitingLine / 100, { style: 'percent' }),
            })}
            <InfoTooltip>
                {t('servers.list.legend_detail', {
                    factor: format.number(defaults.load_per_core),
                })}
            </InfoTooltip>
        </p>
    );
}

/** "4 vCPU · 8 GB", from the newest sample. */
export function useServerSize() {
    const { t } = useTranslation();
    const format = useFormat();
    return (values: ServerValues) =>
        t('servers.size', {
            cores: t('servers.gauge.cores', {
                count: values.cores,
                formattedCount: format.number(values.cores),
            }),
            memory: format.bytes(values.memory_total_bytes),
        });
}

/** Up time, reboot and updates as one meta line in the check-header style; Reboot required in the warning colour. */
export function ServerFacts({ values }: { values: ServerValues }) {
    const { t } = useTranslation();
    const format = useFormat();
    const facts = [
        t('servers.fact.up', {
            duration: format.compactDuration(values.uptime_seconds),
        }),
        ...(values.reboot_required === true
            ? [
                  <span key="reboot" className="text-status-warn">
                      {t('servers.fact.reboot_required')}
                  </span>,
              ]
            : []),
        ...(values.updates_pending === null
            ? []
            : [
                  values.updates_pending === 0
                      ? t('servers.fact.no_updates')
                      : // A known 0 is said; an unknown security count (null) is left out.
                        values.updates_security !== null
                        ? t('servers.fact.updates_security', {
                              count: values.updates_pending,
                              formattedCount: format.number(
                                  values.updates_pending,
                              ),
                              security: format.number(values.updates_security),
                          })
                        : t('servers.fact.updates', {
                              count: values.updates_pending,
                              formattedCount: format.number(
                                  values.updates_pending,
                              ),
                          }),
              ]),
    ];
    return (
        <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-foreground-faint">
            {facts.map((fact, index) => (
                <span key={index} className="inline-flex gap-x-2.5">
                    {index > 0 && <span aria-hidden>·</span>}
                    {fact}
                </span>
            ))}
        </span>
    );
}
