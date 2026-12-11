import { show as checkShow } from '@/routes/sites/checks';

/** An incident lives in its check page; `/incidents/{id}` is only the permalink that redirects there. */
export function incidentUrl(
    siteId: number,
    incident: { id: number; check_id: number },
): string {
    return checkShow.url(
        { site: siteId, check: incident.check_id },
        { query: { incident: incident.id } },
    );
}
