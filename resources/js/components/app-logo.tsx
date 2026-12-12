import { usePage } from '@inertiajs/react';
import { Link } from '@/components/link';
import { useEffect, useRef, useState, type ComponentProps } from 'react';
import { useTranslation } from 'react-i18next';
import {
    HeptapodMark,
    type MarkGroup,
    type MarkTone,
    type MarkUpdate,
} from '@/components/heptapod-mark';
import {
    Tooltip,
    TooltipContent,
    TooltipDetails,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useFormat } from '@/hooks/use-format';
import { statusLabels } from '@/lib/status';
import { cn } from '@/lib/utils';
import type { SiteState } from '@/types/monitoring';

/** Matches the longest recovered keyframe run in heptapod-mark.css (2020 ms + the 180 ms wash delay). */
const recoveredMs = 2200;

export type BrandState = {
    /** What is broken now across sites, servers and Heptapod itself, plus stopped monitoring or alerting (ShellMarkData). */
    count: number;
    /** The same count per colour, for the mark's digit sequence. */
    groups: MarkGroup[];
    /** Down among it: red; Failed: amber. During the recovered one-shot, the tone it recovered from. */
    tone: MarkTone;
    recovered: boolean;
    /** Null during the recovered one-shot: it only confirms, there is nothing to open. */
    href: string | null;
    label: string;
    /** The worst state among the count, for the tooltip's status line. */
    state: SiteState;
    /** One line per kind with a count by state, in the words of the Status rings. */
    kinds: string[];
    /** Owners and Admins only: a newer release is out. `label` is the full sentence for screen readers; the tooltip
     * shows `headline` under its "Heptapod" title. */
    update: { mark: MarkUpdate; label: string; headline: string } | null;
};

/** The Heptapod lockup: the live mark and the outlined lowercase wordmark. Size follows `--brand-mark-h`. */
export default function AppLogo({
    brand,
    markOnly = false,
}: {
    brand?: BrandState;
    markOnly?: boolean;
}) {
    return (
        <span className="hp-brand" role="img" aria-label="Heptapod">
            <HeptapodMark
                groups={brand?.groups ?? []}
                tone={brand?.tone ?? null}
                recovered={brand?.recovered ?? false}
                update={brand?.update?.mark}
            />
            {!markOnly && <span className="hp-word" />}
        </span>
    );
}

/**
 * The shell's brand link (sidebar, mobile bar). Accepts the props a Slot (`asChild`) passes on.
 * During the recovered one-shot it is not a link.
 */
export function BrandLink({
    markOnly = false,
    tooltipSide = 'right',
    className,
    ...props
}: Omit<ComponentProps<typeof Link>, 'href'> & {
    markOnly?: boolean;
    /** The phone bar has no room to the right of the centred brand. */
    tooltipSide?: 'right' | 'bottom';
}) {
    const brand = useBrandState();
    const { t } = useTranslation();
    const version = usePage().props.heptapodVersion;
    const label = [`Heptapod · ${brand.label}`, brand.update?.label]
        .filter(Boolean)
        .join(' · ');
    const content = <AppLogo brand={brand} markOnly={markOnly} />;
    const trigger =
        brand.href === null ? (
            <span
                {...(props as unknown as ComponentProps<'span'>)}
                role="img"
                aria-label={label}
                tabIndex={0}
                className={cn('hp-brand-link rounded-md focus-ring', className)}
            >
                {content}
            </span>
        ) : (
            <Link
                {...props}
                href={brand.href}
                aria-label={label}
                className={cn('hp-brand-link rounded-md focus-ring', className)}
            >
                {content}
            </Link>
        );
    return (
        <Tooltip>
            <TooltipTrigger asChild>{trigger}</TooltipTrigger>
            {/* Below the centred phone brand, centred too: aligned to its start it ran off the right edge at 390 px. */}
            <TooltipContent
                side={tooltipSide}
                align={tooltipSide === 'bottom' ? 'center' : 'start'}
            >
                <TooltipDetails
                    subject={
                        <>
                            Heptapod
                            {version && version !== 'unknown' && (
                                // The installed version, for everyone signed in; the update line names only the new one.
                                <span className="ml-2 text-tooltip-muted">
                                    <span className="sr-only">, </span>
                                    {version}
                                </span>
                            )}
                        </>
                    }
                    facts={[
                        ...(brand.update
                            ? [<UpdateNotice key="update" {...brand.update} />]
                            : []),
                        ...brand.kinds,
                    ]}
                    status={{ state: brand.state, label: brand.label }}
                    hint={brand.href === null ? undefined : t('View status')}
                />
            </TooltipContent>
        </Tooltip>
    );
}

/** The shell brand: the mark's count from the shared health prop, the recovered one-shot and the link to Status. */
export function useBrandState(): BrandState {
    const { t } = useTranslation();
    const format = useFormat();
    const { overallHealth, appUpdate } = usePage().props;
    const mark = overallHealth?.mark;
    const count = mark?.count ?? 0;
    const state = mark?.state ?? 'ok';
    const tone = useRecovered(
        count,
        state === 'down' ? 'down' : state === 'failed' ? 'failed' : null,
    );
    const available =
        appUpdate?.status === 'available' && appUpdate.latest !== null;
    const update: BrandState['update'] = available
        ? {
              mark: appUpdate.security ? 'security' : 'update',
              label: t(
                  appUpdate.security
                      ? 'Heptapod :version includes a security fix.'
                      : 'Heptapod :version is available.',
                  { version: appUpdate.latest },
              ),
              headline: t(
                  appUpdate.security
                      ? ':version includes a security fix.'
                      : ':version is available.',
                  { version: appUpdate.latest },
              ),
          }
        : null;
    const states = (counts: [SiteState, number][]) =>
        counts
            .filter(([, n]) => n > 0)
            .map(([word, n]) => `${format.number(n)} ${t(statusLabels[word])}`)
            .join(' · ');
    const kinds = mark
        ? (
              [
                  [
                      'brand.sites',
                      states([
                          ['down', mark.sites_down],
                          ['failed', mark.sites_failed],
                          ['check-error', mark.sites_check_error],
                      ]),
                  ],
                  [
                      'brand.servers',
                      states([
                          ['failed', mark.servers_failed],
                          ['check-error', mark.servers_check_error],
                      ]),
                  ],
                  [
                      'brand.system',
                      states([['check-error', mark.system_issues]]),
                  ],
              ] as const
          )
              .filter(([, line]) => line !== '')
              .map(([key, line]) => t(key, { states: line }))
              .concat(
                  mark.monitoring === 'ok'
                      ? []
                      : t(
                            mark.monitoring === 'down'
                                ? 'Monitoring stopped'
                                : 'Monitoring degraded',
                        ),
                  mark.no_alert_route ? t('No alert route') : [],
              )
        : [];
    const groups: MarkGroup[] = mark
        ? [
              { tone: 'down', count: mark.sites_down },
              {
                  tone: 'failed',
                  count: mark.sites_failed + mark.servers_failed,
              },
              {
                  tone: null,
                  count:
                      count -
                      mark.sites_down -
                      mark.sites_failed -
                      mark.servers_failed,
              },
          ]
        : [];
    return {
        update,
        count,
        groups,
        tone: tone.tone,
        recovered: tone.recovered,
        href: tone.recovered ? null : '/status',
        label:
            count > 0
                ? t('brand.broken', {
                      count,
                      formattedCount: format.number(count),
                  })
                : t('brand.all_clear'),
        state,
        kinds,
    };
}

/**
 * The recovered one-shot after the count falls to zero, never on first render, in the tone the digit had: otherwise the
 * current tone. Skipped under reduced motion and in a hidden tab; hiding the tab mid-shot applies the final state at once.
 */
function useRecovered(
    count: number,
    tone: MarkTone,
): { recovered: boolean; tone: MarkTone } {
    const previous = useRef({ count, tone });
    const [recoveredFrom, setRecoveredFrom] = useState<{
        tone: MarkTone;
    } | null>(null);
    useEffect(() => {
        const was = previous.current;
        previous.current = { count, tone };
        if (count > 0) {
            setRecoveredFrom(null);
            return;
        }
        if (
            was.count === 0 ||
            document.hidden ||
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            return;
        }
        setRecoveredFrom({ tone: was.tone });
        const finish = () => setRecoveredFrom(null);
        const timer = window.setTimeout(finish, recoveredMs);
        const onHidden = () => {
            if (document.hidden) {
                window.clearTimeout(timer);
                finish();
            }
        };
        document.addEventListener('visibilitychange', onHidden);
        return () => {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onHidden);
        };
    }, [count, tone]);
    return recoveredFrom
        ? { recovered: true, tone: recoveredFrom.tone }
        : { recovered: false, tone };
}

/**
 * The update line of the mark's tooltip, tied to the lit stem: a stem-shaped marker and the headline in the stem's colour
 * (the tooltip's own status tokens, AA on its dark surface), the explanation muted below.
 */
function UpdateNotice({ mark, headline }: NonNullable<BrandState['update']>) {
    const { t } = useTranslation();
    const security = mark === 'security';
    return (
        <span className="my-0.5 block">
            <span
                className={cn(
                    'flex items-start gap-1.5',
                    security ? 'text-status-down' : 'text-status-warn',
                )}
            >
                <span
                    aria-hidden="true"
                    className={cn(
                        // Upright like the lit stem; centred on the first 17px line when the headline wraps.
                        'mt-1 h-2.5 w-1 shrink-0 rounded-full',
                        security ? 'bg-status-down' : 'bg-status-warn',
                    )}
                />
                {headline}
            </span>
            <span className="block">
                {t(
                    'An update of Heptapod itself, not of a site. Details in Updates & backups.',
                )}
            </span>
        </span>
    );
}
