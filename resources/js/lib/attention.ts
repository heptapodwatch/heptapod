import {
    bySeverity,
    checkState,
    isAttentionState,
    statusLabels,
} from '@/lib/status';
import type { CheckKey, SiteState } from '@/types/monitoring';

type Check = Heptapod.Data.Ui.CheckStripData;

/** The order of check types on a site: its rail, its settings, and ties in its Needs attention. */
export const siteCheckOrder: CheckKey[] = [
    'uptime',
    'performance',
    'certificate_health',
    'domain',
    'dns',
    'sitemap',
    'broken_links',
    'mixed_content',
    'lighthouse',
    'application_health',
    'cron',
    'mail_delivery',
];

/** Down, Failed, Check error, Warning, unavailable or without current data (stale or freshness-suppressed). */
export function needsAttention(check: Check): boolean {
    if (!check.enabled) return false;
    const state = checkState(check);
    return (
        isAttentionState(state) ||
        state === 'unavailable' ||
        check.not_fresh ||
        check.freshness_suppressed_by !== null
    );
}

export function canonicalOrder(check: Check): number {
    return siteCheckOrder.indexOf(check.key);
}

export function byAttention(left: Check, right: Check): number {
    return (
        bySeverity(checkState(left), checkState(right)) ||
        canonicalOrder(left) - canonicalOrder(right) ||
        left.id - right.id
    );
}

/** Paused or in maintenance: its checks keep their state, but nothing on the site needs anyone. */
export function isSilenced(site: { state: SiteState }): boolean {
    return site.state === 'paused' || site.state === 'maintenance';
}

/**
 * The deploy a site needs attention for (a failed one, or one that never finished), which heads its Needs attention and
 * names its Why; none on a silenced site, or while deploys are off.
 */
export function deployAttention(site: {
    state: SiteState;
    deploy_attention: Heptapod.Contracts.DeployMarkerData | null;
}): Heptapod.Contracts.DeployMarkerData | null {
    return isSilenced(site) ? null : site.deploy_attention;
}

/**
 * What needs attention on a site, worst first: the one definition behind the site rail's group, the site page's Needs
 * attention and a site's Why on Status, Sites and a client.
 */
export function attentionChecks(
    site: { state: SiteState },
    checks: Check[],
): Check[] {
    return isSilenced(site)
        ? []
        : checks.filter(needsAttention).toSorted(byAttention);
}

/**
 * The status shape of one check in the rail and in the Needs attention card: a check without current data shows the
 * check-error ring, never OK.
 */
export function attentionState(check: Check, snoozed: boolean): SiteState {
    if (snoozed) return check.state;
    const state = checkState(check);
    return check.not_fresh && !check.freshness_suppressed_by && state === 'ok'
        ? 'check-error'
        : state;
}

/** The word beside that shape: a check without current data says so; any other check says its state. */
export function attentionLabel(check: Check, state: SiteState): string {
    return check.freshness_suppressed_by
        ? 'No current data'
        : check.not_fresh
          ? 'freshness.not_fresh'
          : statusLabels[state];
}
