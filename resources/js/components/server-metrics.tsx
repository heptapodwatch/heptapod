import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { InfoTooltip } from '@/components/info-tooltip';
import { diskTone, memoryTone, ServerMeter } from '@/components/server-meter';
import { diskThreshold, memoryUsedPercent } from '@/components/server-values';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useFormat } from '@/hooks/use-format';
import { cn } from '@/lib/utils';

type Metrics = Heptapod.Addons.Servers.Data.ServerMetricsData;
type ServerRow = Heptapod.Addons.Servers.Data.ServerRowData;
type ReportingServer = ServerRow & { values: ServerValues };
type Verdict = Heptapod.Addons.Servers.Data.ServerVerdictData;
type ServerValues = Heptapod.Addons.Servers.Data.ServerValuesData;
type Thresholds = Heptapod.Addons.Servers.Data.ServerThresholdsData;
type Size = 'list' | 'strip';

/** A share in percent: one decimal below 10 %, so 0.4 % does not read as 0 %. */
export function usePercentText() {
    const format = useFormat();
    return (value: number) =>
        format.number(value / 100, {
            style: 'percent',
            maximumFractionDigits: value > 0 && value < 10 ? 1 : 0,
        });
}

/**
 * 24 hours as a line with its dashed threshold, from 0 to the larger of the peak and 1.5 × the threshold. Inside a
 * row link (`inLink`, the list's mobile card) it is no focus target of its own: the label stays its accessible name.
 */
function ThresholdSparkline({
    values,
    threshold,
    label,
    warn,
    size,
    inLink,
}: {
    values: (number | null)[];
    threshold: number;
    label: string;
    warn: boolean;
    size: Size;
    inLink: boolean;
}) {
    const width = size === 'strip' ? 160 : 80;
    const height = size === 'strip' ? 40 : 24;
    const peak = Math.max(
        threshold * 1.5,
        ...values.flatMap((value) => (value === null ? [] : [value])),
    );
    const x = (index: number) =>
        (index * (width - 2)) / Math.max(1, values.length - 1) + 1;
    const y = (value: number) => height - 2 - ((height - 4) * value) / peak;
    const points = values
        .map((value, index) =>
            value === null
                ? null
                : `${x(index).toFixed(1)},${y(value).toFixed(1)}`,
        )
        .filter(Boolean)
        .join(' ');
    const chart = (
        <svg width={width} height={height} className="block" aria-hidden>
            <line
                x1={0}
                x2={width}
                y1={y(threshold)}
                y2={y(threshold)}
                stroke="var(--status-down)"
                strokeOpacity={0.6}
                strokeDasharray="2 2"
            />
            <polyline
                points={points}
                fill="none"
                stroke={warn ? 'var(--status-warn)' : 'var(--muted-foreground)'}
                strokeWidth={1.5}
                strokeLinejoin="round"
            />
        </svg>
    );
    if (inLink) {
        return (
            <span role="img" aria-label={label} className="block shrink-0">
                {chart}
            </span>
        );
    }
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <span
                    role="img"
                    aria-label={label}
                    tabIndex={0}
                    className="block shrink-0 rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    {chart}
                </span>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

/**
 * Waiting: the 24-hour sparkline of the share of time processes waited, the average share and its main cause. Without
 * PSI the load per vCPU against its threshold and the share of the day at or over it, named as load. Inside a row link
 * (`inLink`) nothing in it takes focus; the legend and the server page explain the fallback.
 */
export function WaitingCell({
    metrics,
    thresholds,
    size = 'list',
    inLink = false,
}: {
    metrics: Metrics;
    thresholds: Thresholds;
    size?: Size;
    inLink?: boolean;
}) {
    const { t } = useTranslation();
    const percent = usePercentText();
    const strip = size === 'strip';
    const psi = metrics.psi && metrics.waiting_share !== null;
    // The number the list sorts by; none without samples in the 24 hours.
    const share = psi ? metrics.waiting_share : metrics.load_busy_share;
    const cause = metrics.waiting_cause
        ? t(`servers.metrics.cause_${metrics.waiting_cause}`)
        : '';
    return (
        <span
            className={cn(
                'inline-flex gap-2',
                strip ? 'flex-col items-start' : 'items-center',
            )}
        >
            <ThresholdSparkline
                size={size}
                inLink={inLink}
                values={metrics.series.map((point) =>
                    psi ? point.waiting : point.load,
                )}
                threshold={
                    psi ? metrics.waiting_line : thresholds.load_per_core
                }
                warn={metrics.short}
                label={
                    share === null
                        ? t('servers.metrics.no_samples')
                        : psi
                          ? t('servers.metrics.waiting_spark', {
                                share: percent(share),
                                cause,
                                threshold: percent(metrics.waiting_line),
                            })
                          : t('servers.metrics.load_spark', {
                                busy: percent(share),
                                threshold: thresholds.load_per_core,
                            })
                }
            />
            <span className="flex flex-col">
                {share === null ? (
                    <NoValue size={size} />
                ) : (
                    <span
                        className={cn(
                            'font-mono tabular-nums',
                            strip ? 'text-stat' : 'text-xs',
                        )}
                    >
                        {percent(share)}
                    </span>
                )}
                {psi ? (
                    <span className="text-xs whitespace-nowrap text-muted-foreground">
                        {cause}
                    </span>
                ) : (
                    <span className="inline-flex items-center gap-0.5 text-xs whitespace-nowrap text-muted-foreground">
                        {t('servers.metrics.load_fallback')}
                        {!inLink && (
                            <InfoTooltip>
                                {t('servers.metrics.no_psi')}
                            </InfoTooltip>
                        )}
                    </span>
                )}
            </span>
        </span>
    );
}

/** A figure without samples in the 24 hours: a dash, named for screen readers; it sorts last. */
function NoValue({ size }: { size: Size }) {
    const { t } = useTranslation();
    return (
        <span
            className={cn(
                'font-mono text-muted-foreground tabular-nums',
                size === 'strip' ? 'text-stat' : 'text-xs',
            )}
        >
            <span aria-hidden>—</span>
            <span className="sr-only">{t('servers.metrics.no_samples')}</span>
        </span>
    );
}

/**
 * RAM: the 24-hour peak (the number the list sorts by) as the line and the number, now as the marker; the colour from
 * memoryTone. Without samples in the 24 hours a dash.
 */
export function MemoryCell({
    server,
    metrics,
    size = 'list',
}: {
    server: ReportingServer;
    metrics: Metrics;
    size?: Size;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const thresholds = server.thresholds;
    const now = memoryUsedPercent(server.values);
    const peak = metrics.memory_peak;
    if (peak === null) return <NoValue size={size} />;
    return (
        <ServerMeter
            size={size}
            value={peak}
            marker={now}
            threshold={thresholds.memory_percent}
            tone={memoryTone(server)}
            text={format.number(Math.round(peak))}
            failedWord={t('servers.gauge.low_memory')}
            label={t('servers.metrics.memory_label', {
                peak: Math.round(peak),
                now: Math.round(now),
                threshold: thresholds.memory_percent,
            })}
        />
    );
}

/**
 * A disk the reader chose (ServerRowData.disks, fullest first: the list shows the first and sorts by it): used now as the
 * line and the number, the 24-hour peak as the marker; in the list its forecast below. A dash when there is none (no
 * disk with a size reported), which sorts last.
 */
export function DiskCell({
    server,
    mount,
    metrics,
    size = 'list',
}: {
    server: ServerRow;
    mount: string | undefined;
    metrics: Metrics;
    size?: Size;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const shown = server.disks.find((disk) => disk.mount === mount);
    if (shown === undefined) return <NoValue size={size} />;
    const now = shown.used;
    const disk = metrics.disks.find((item) => item.mount === shown.mount);
    const peak = disk?.peak ?? null;
    const threshold = diskThreshold(server.thresholds, shown.mount);
    return (
        <span className="inline-flex flex-col items-start gap-0.5">
            <ServerMeter
                size={size}
                value={now}
                marker={peak}
                threshold={threshold}
                tone={diskTone(server, shown.mount)}
                text={format.number(Math.round(now))}
                failedWord={t('servers.gauge.almost_full')}
                label={
                    peak === null
                        ? t('servers.metrics.disk_label_no_peak', {
                              mount: shown.mount,
                              now: Math.round(now),
                              threshold,
                          })
                        : t('servers.metrics.disk_label', {
                              mount: shown.mount,
                              now: Math.round(now),
                              peak: Math.round(peak),
                              threshold,
                          })
                }
            />
            {size === 'list' && disk?.full_in_days != null && (
                <span className="text-xs whitespace-nowrap text-status-warn">
                    {t('servers.metrics.full_in_short', {
                        count: disk.full_in_days,
                        formattedCount: format.number(disk.full_in_days),
                    })}
                </span>
            )}
        </span>
    );
}

/** One verdict as a sentence: the resource, what its days say and when. */
export function useVerdictText() {
    const { t } = useTranslation();
    const format = useFormat();
    return (verdict: Verdict) => {
        const resource =
            verdict.resource === 'disk'
                ? t('servers.verdict.resource_disk', { mount: verdict.mount })
                : t(`servers.verdict.resource_${verdict.resource}`);
        const count =
            verdict.kind === 'unused' || verdict.kind === 'short'
                ? verdict.of_days
                : (verdict.days ?? 0);
        return t(`servers.verdict.${verdict.kind}`, {
            resource,
            count,
            formattedCount: format.number(count),
            of: format.number(verdict.of_days),
            percent: format.number((verdict.percent ?? 0) / 100, {
                style: 'percent',
            }),
            time: verdict.at === null ? '' : format.time(verdict.at),
        });
    };
}

/** The verdict lines under a summary cell; Mostly unused in the quiet tone. */
function VerdictLines({ verdicts }: { verdicts: Verdict[] }) {
    const text = useVerdictText();
    if (verdicts.length === 0) return null;
    return (
        <ul className="space-y-0.5 text-xs text-muted-foreground">
            {verdicts.map((verdict) => (
                <li
                    key={`${verdict.resource}:${verdict.mount ?? ''}`}
                    className={cn(
                        verdict.kind !== 'unused' && 'text-foreground',
                    )}
                >
                    {text(verdict)}
                </li>
            ))}
        </ul>
    );
}

function SummaryCell({
    title,
    children,
    meta,
    verdicts,
}: {
    title: ReactNode;
    children: ReactNode;
    meta: ReactNode;
    verdicts: Verdict[];
}) {
    return (
        <div className="grid min-w-0 content-start gap-2">
            <span className="text-xs text-muted-foreground">{title}</span>
            {children}
            <span className="text-xs leading-relaxed text-foreground-faint">
                {meta}
            </span>
            <VerdictLines verdicts={verdicts} />
        </div>
    );
}

/**
 * The server page's summary in the list row's shape, larger: Waiting (or the load without PSI) with the CPU and disk
 * I/O verdicts, the RAM peak with memory's, then each shown mount, fullest first, with its own. Each with its facts.
 */
export function ServerSummaryStrip({
    server,
    metrics,
    verdicts,
}: {
    server: ReportingServer;
    metrics: Metrics;
    verdicts: Verdict[];
}) {
    const { values, thresholds } = server;
    const { t } = useTranslation();
    const format = useFormat();
    const percent = usePercentText();
    const of = (resource: Verdict['resource'], mount: string | null = null) =>
        verdicts.filter(
            (verdict) =>
                verdict.resource === resource && verdict.mount === mount,
        );
    const alertAt = (value: number) => (
        <span className="block">
            {t('servers.gauge.alert_at', { percent: percent(value) })}
        </span>
    );
    const bytes = new Map(
        values.filesystems.map((filesystem) => [filesystem.mount, filesystem]),
    );
    const psi = metrics.psi;
    return (
        <section
            aria-label={t('servers.gauge.title')}
            // As many meters per row as the content holds, and no empty column: a server has three or more of them.
            className="grid grid-cols-[repeat(auto-fit,minmax(13rem,1fr))] gap-x-8 gap-y-6 rounded-xl border bg-card p-4"
        >
            <SummaryCell
                title={t(
                    psi
                        ? 'servers.metrics.waiting'
                        : 'servers.metrics.load_per_vcpu',
                )}
                meta={
                    psi
                        ? t('servers.metrics.waiting_meta', {
                              threshold: percent(metrics.waiting_line),
                          })
                        : t('servers.metrics.load_meta', {
                              threshold: format.number(
                                  thresholds.load_per_core,
                              ),
                          })
                }
                verdicts={[...of('cpu'), ...of('io')]}
            >
                <WaitingCell
                    metrics={metrics}
                    thresholds={thresholds}
                    size="strip"
                />
            </SummaryCell>
            <SummaryCell
                title={t('servers.metrics.memory_peak')}
                meta={
                    <>
                        {t('servers.gauge.memory_meta', {
                            used: format.bytes(
                                values.memory_total_bytes -
                                    values.memory_available_bytes,
                            ),
                            total: format.bytes(values.memory_total_bytes),
                        })}
                        {alertAt(thresholds.memory_percent)}
                    </>
                }
                verdicts={of('memory')}
            >
                <MemoryCell server={server} metrics={metrics} size="strip" />
            </SummaryCell>
            {server.disks.map(({ mount }) => (
                <SummaryCell
                    key={mount}
                    title={t('servers.gauge.disk', { mount })}
                    meta={
                        <>
                            {bytes.has(mount) &&
                                t('servers.gauge.disk_meta', {
                                    free: format.bytes(
                                        bytes.get(mount)!.free_bytes,
                                    ),
                                    total: format.bytes(
                                        bytes.get(mount)!.total_bytes,
                                    ),
                                })}
                            {alertAt(diskThreshold(thresholds, mount))}
                        </>
                    }
                    verdicts={of('disk', mount)}
                >
                    <DiskCell
                        server={server}
                        mount={mount}
                        metrics={metrics}
                        size="strip"
                    />
                </SummaryCell>
            ))}
            <p className="col-span-full flex items-center gap-1 text-xs text-muted-foreground">
                {t('servers.metrics.strip_legend')}
                <InfoTooltip>
                    {t('servers.metrics.strip_legend_detail')}
                </InfoTooltip>
            </p>
        </section>
    );
}
