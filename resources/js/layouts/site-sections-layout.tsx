import { router } from '@inertiajs/react';
import { ExternalLink, Settings } from 'lucide-react';
import { useEffect, useState, type PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import { StatusBadge, StatusDot } from '@/components/monitoring';
import { Rail, type RailEntry } from '@/components/rail';
import { SiteAvatar } from '@/components/site-avatar';
import { siteCheckOrder } from '@/components/site-checks-list';
import { TextLink } from '@/components/text-link';
import { TooltipHint, TruncatedText } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { SidebarMenuAction } from '@/components/ui/sidebar';
import { useFormat } from '@/hooks/use-format';
import { checkShortState } from '@/lib/check-short-state';
import {
    bySeverity,
    checkState,
    isAttentionState,
    isSnoozed,
    siteStateLabel,
    statusLabels,
} from '@/lib/status';
import type { SiteState } from '@/types/monitoring';
import { cn } from '@/lib/utils';
import { show as clientShow } from '@/routes/clients';
import { settings as siteSettings, show as siteShow } from '@/routes/sites';
import { show as checkShow } from '@/routes/sites/checks';

type Site = Heptapod.Data.Ui.SiteRowData;
type Check = Heptapod.Data.Ui.CheckStripData;

/** The rail's two groups as check IDs, in display order. */
type RailPlacement = { attention: number[]; other: number[] };

/** Down, Failed, Check error, Warning, unavailable or without current data (stale or freshness-suppressed). */
function needsAttention(check: Check): boolean {
    if (!check.enabled) return false;
    const state = checkState(check);
    return (
        isAttentionState(state) ||
        state === 'unavailable' ||
        check.not_fresh ||
        check.freshness_suppressed_by !== null
    );
}

function canonicalOrder(check: Check): number {
    return siteCheckOrder.indexOf(check.key);
}

function byAttention(left: Check, right: Check): number {
    return (
        bySeverity(checkState(left), checkState(right)) ||
        canonicalOrder(left) - canonicalOrder(right) ||
        left.id - right.id
    );
}

function byCanonical(left: Check, right: Check): number {
    return (
        Number(!left.enabled) - Number(!right.enabled) ||
        canonicalOrder(left) - canonicalOrder(right) ||
        left.id - right.id
    );
}

function placeChecks(checks: Check[]): RailPlacement {
    return {
        attention: checks
            .filter(needsAttention)
            .toSorted(byAttention)
            .map((check) => check.id),
        other: checks
            .filter((check) => !needsAttention(check))
            .toSorted(byCanonical)
            .map((check) => check.id),
    };
}

/** Takes the moved checks out of their places and inserts each at its sorted position in its current group; nothing else moves. */
function moveChecks(
    placement: RailPlacement,
    moved: Check[],
    byId: Map<number, Check>,
): RailPlacement {
    const ids = new Set(moved.map((check) => check.id));
    const next = {
        attention: placement.attention.filter((id) => !ids.has(id)),
        other: placement.other.filter((id) => !ids.has(id)),
    };
    for (const check of moved) {
        const attention = needsAttention(check);
        const group = attention ? next.attention : next.other;
        const compare = attention ? byAttention : byCanonical;
        const index = group.findIndex((id) => {
            const placed = byId.get(id);
            return placed !== undefined && compare(check, placed) < 0;
        });
        group.splice(index === -1 ? group.length : index, 0, check.id);
    }
    return next;
}

/** The check a write visit changed: any non-GET visit to one of this site's check routes, except a run or its cancel, whose result arrives later. */
function writtenCheckId(siteId: number, url: URL): number | null {
    const match = /^\/sites\/(\d+)\/checks\/(\d+)(\/[^/]+)?/.exec(url.pathname);
    if (!match || Number(match[1]) !== siteId) return null;
    return match[3] === '/run' || match[3] === '/cancel'
        ? null
        : Number(match[2]);
}

/** The status shape of one rail item: a check without current data shows the check-error ring. */
function railDotState(check: Check, snoozed: boolean): SiteState {
    if (snoozed) return check.state;
    const state = checkState(check);
    return check.not_fresh && !check.freshness_suppressed_by && state === 'ok'
        ? 'check-error'
        : state;
}

/** The check's status shape; hidden from screen readers when the short state beside it already says the same word. */
function RailDot({
    check,
    shortState,
    now,
    className,
}: {
    check: Check;
    shortState: string;
    now: number;
    className?: string;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const snoozed = isSnoozed(check, now);
    const state = railDotState(check, snoozed);
    const label = snoozed
        ? t('Snoozed until {{time}}', {
              time: format.timestamp(check.snoozed_until!),
          })
        : t(
              check.freshness_suppressed_by
                  ? 'No current data'
                  : check.not_fresh
                    ? 'freshness.not_fresh'
                    : statusLabels[state],
          );
    return (
        <span
            className={cn('inline-flex shrink-0', className)}
            aria-hidden={label === shortState || undefined}
        >
            <StatusDot state={state} snoozed={snoozed} label={label} />
        </span>
    );
}

function SiteIdentity({
    site,
    client,
    host,
    maintenance,
}: {
    site: Site;
    client: Heptapod.Data.Ui.ClientData | null;
    host: string;
    maintenance: Heptapod.Data.Ui.MaintenanceSiteHeaderData | null;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-1.5">
            {client && (
                <div className="text-xs text-muted-foreground">
                    <TextLink
                        variant="secondary"
                        href={clientShow.url(client.id)}
                    >
                        {client.name}
                    </TextLink>
                </div>
            )}
            <div className="flex items-center gap-2">
                <SiteAvatar
                    name={site.identity.name}
                    iconUrl={site.identity.icon_url}
                    iconBacking={site.identity.icon_backing}
                />
                <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-1">
                        <TruncatedText content={site.identity.name}>
                            <span className="truncate text-section">
                                {site.identity.name}
                            </span>
                        </TruncatedText>
                        <TooltipHint content={site.identity.url}>
                            <Button
                                variant="ghost"
                                size="icon-xs"
                                asChild
                                className="shrink-0 text-muted-foreground"
                            >
                                <a
                                    href={site.identity.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    aria-label={t('Open site')}
                                >
                                    <ExternalLink className="size-3.5" />
                                </a>
                            </Button>
                        </TooltipHint>
                    </div>
                    <p className="truncate font-mono text-xs text-muted-foreground">
                        {host}
                    </p>
                </div>
            </div>
            <SiteStateBadges site={site} maintenance={maintenance} />
        </div>
    );
}

/** Paused and active maintenance, under the site's name. */
function SiteStateBadges({
    site,
    maintenance,
}: {
    site: Site;
    maintenance: Heptapod.Data.Ui.MaintenanceSiteHeaderData | null;
}) {
    const paused = site.identity.state === 'paused';
    const maintenanceActive = maintenance?.state === 'active';
    if (!paused && !maintenanceActive) return null;
    return (
        <div className="flex flex-wrap items-center gap-1.5 px-2 pt-1.5">
            {paused && (
                <StatusBadge state="paused" label={siteStateLabel(site)} />
            )}
            {maintenanceActive && <StatusBadge state="maintenance" />}
        </div>
    );
}

/**
 * The frame of every site page (the site page, each check, Settings): the site rail on the left (a picker below lg), the
 * section on the right. The rail never re-sorts under the user: groups and order are taken when the page opens; after
 * this tab's own successful write to a check only that check moves; live updates and new arrivals (placed once, at the
 * end of their group) change nothing else.
 */
export function SiteSectionsLayout({
    site,
    client,
    checks,
    value,
    canOpenSettings,
    maintenance,
    children,
}: PropsWithChildren<{
    site: Site;
    client: Heptapod.Data.Ui.ClientData | null;
    /** The listed checks: every enabled one, plus the viewed one when it is turned off. */
    checks: Check[];
    /** The active section: 'site' (the site page), 'settings' or the check ID. */
    value: string;
    canOpenSettings: boolean;
    maintenance: Heptapod.Data.Ui.MaintenanceSiteHeaderData | null;
}>) {
    const { t } = useTranslation();
    const format = useFormat();
    const byId = new Map(checks.map((check) => [check.id, check]));
    // Inertia remounts the page on navigation, so this is taken once per visit.
    const [placement, setPlacement] = useState(() => placeChecks(checks));
    // Checks this tab changed through a successful write; they move once the response has rendered.
    const [ownChanges, setOwnChanges] = useState<number[]>([]);
    useEffect(() => {
        const writes = new Map<string, number>();
        const stopBefore = router.on('before', (event) => {
            const visit = event.detail.visit;
            if (['get', 'query'].includes(visit.method)) return;
            const checkId = writtenCheckId(site.id, visit.url);
            if (checkId !== null) writes.set(visit.id, checkId);
        });
        const stopSuccess = router.on('success', (event) => {
            const checkId =
                event.detail.visitId === undefined
                    ? undefined
                    : writes.get(event.detail.visitId);
            if (checkId === undefined) return;
            writes.delete(event.detail.visitId!);
            setOwnChanges((ids) => [...ids, checkId]);
        });
        return () => {
            stopBefore();
            stopSuccess();
        };
    }, [site.id]);
    const placed = new Set([...placement.attention, ...placement.other]);
    const arrivals = checks.filter((check) => !placed.has(check.id));
    if (ownChanges.length > 0 || arrivals.length > 0) {
        const moved = placeChecks(arrivals);
        const next = moveChecks(
            placement,
            checks.filter((check) => ownChanges.includes(check.id)),
            byId,
        );
        setPlacement({
            attention: [...next.attention, ...moved.attention],
            other: [...next.other, ...moved.other],
        });
        setOwnChanges([]);
    }
    const now = Date.now();
    const inOrder = (ids: number[]) => ids.flatMap((id) => byId.get(id) ?? []);
    const attentionChecks = inOrder(placement.attention);
    const otherChecks = inOrder(placement.other);
    const host = new URL(site.identity.url).host;

    const checkEntry = (check: Check): RailEntry => {
        const shortState = checkShortState(check, t, format, now);
        return {
            key: String(check.id),
            href: checkShow.url({ site: site.id, check: check.id }),
            label: t(check.label_key),
            detail: shortState,
            mark: (
                <RailDot
                    check={check}
                    shortState={shortState}
                    now={now}
                    className="mt-1"
                />
            ),
            active: value === String(check.id),
            muted: !check.enabled,
        };
    };

    return (
        <Rail
            label={t('Site sections')}
            head={{
                label: client ? (
                    <TextLink
                        variant="secondary"
                        href={clientShow.url(client.id)}
                    >
                        {client.name}
                    </TextLink>
                ) : undefined,
                entry: {
                    key: 'site',
                    href: siteShow.url(site.id),
                    label: site.identity.name,
                    detail: <span className="font-mono">{host}</span>,
                    mark: (
                        <SiteAvatar
                            name={site.identity.name}
                            iconUrl={site.identity.icon_url}
                            iconBacking={site.identity.icon_backing}
                        />
                    ),
                    active: value === 'site',
                    action: (
                        <TooltipHint content={site.identity.url}>
                            <SidebarMenuAction asChild className="top-2">
                                <a
                                    href={site.identity.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    aria-label={t('Open site')}
                                >
                                    <ExternalLink aria-hidden />
                                </a>
                            </SidebarMenuAction>
                        </TooltipHint>
                    ),
                },
                note: <SiteStateBadges site={site} maintenance={maintenance} />,
            }}
            groups={[
                {
                    key: 'attention',
                    label: (
                        <span>
                            {t('Needs attention')} ·{' '}
                            <span className="font-mono tabular-nums">
                                {format.number(attentionChecks.length)}
                            </span>
                        </span>
                    ),
                    entries: attentionChecks.map(checkEntry),
                },
                {
                    key: 'other',
                    label: t(
                        attentionChecks.length > 0
                            ? 'site_sections.other_checks'
                            : 'Checks',
                    ),
                    entries: otherChecks.map(checkEntry),
                },
            ]}
            settings={
                canOpenSettings
                    ? {
                          key: 'settings',
                          href: siteSettings.url(site.id),
                          label: t('Settings'),
                          mark: <Settings aria-hidden />,
                          active: value === 'settings',
                      }
                    : undefined
            }
            phoneHead={
                <SiteIdentity
                    site={site}
                    client={client}
                    host={host}
                    maintenance={maintenance}
                />
            }
            pickerBadge={
                attentionChecks.length > 0 && (
                    <Badge
                        variant="outline"
                        className="font-mono tabular-nums"
                        aria-label={t('site_sections.attention_count', {
                            count: attentionChecks.length,
                            formattedCount: format.number(
                                attentionChecks.length,
                            ),
                        })}
                    >
                        {format.number(attentionChecks.length)}
                    </Badge>
                )
            }
        >
            {children}
        </Rail>
    );
}
