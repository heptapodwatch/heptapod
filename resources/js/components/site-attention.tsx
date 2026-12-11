import { useTranslation } from 'react-i18next';
import { StatusBadge } from '@/components/monitoring';
import { SectionHeading } from '@/components/section-heading';
import { SummaryList, SummaryRow } from '@/components/summary-row';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { useCheckHeadline } from '@/hooks/use-check-headline';
import { useFormat } from '@/hooks/use-format';
import {
    attentionLabel,
    attentionState,
    byAttention,
    needsAttention,
} from '@/layouts/site-sections-layout';
import { isSnoozed } from '@/lib/status';
import { show as checkShow } from '@/routes/sites/checks';

/**
 * What needs attention on a site, in words: one row per check with its state, its headline and since when. The rail
 * lists the same checks with their short state; this says what is wrong. Nothing renders while every check is fine,
 * or while the site is paused or in maintenance: a silenced site needs nobody, as on Status and Sites.
 */
export function SiteAttention({
    site,
}: {
    site: Heptapod.Data.Ui.SiteRowData;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const headline = useCheckHeadline();
    const now = Date.now();
    const silenced = site.state === 'paused' || site.state === 'maintenance';
    const checks = silenced
        ? []
        : site.checks
              .filter((check) => check.enabled && needsAttention(check))
              .toSorted(byAttention);
    if (checks.length === 0) return null;
    // The same shape and word as the check's rail entry: a check without current data is never "OK".
    const badge = (check: (typeof checks)[number]) => {
        const snoozed = isSnoozed(check, now);
        const state = attentionState(check, snoozed);
        return (
            <StatusBadge
                state={state}
                snoozed={snoozed}
                label={attentionLabel(check, state)}
            />
        );
    };
    return (
        <Card className="overflow-hidden" data-site-attention>
            <CardHeader>
                <CardTitle>
                    <SectionHeading>{t('Needs attention')}</SectionHeading>
                    <span className="font-mono text-xs text-muted-foreground tabular-nums">
                        {format.number(checks.length)}
                    </span>
                </CardTitle>
            </CardHeader>
            <SummaryList>
                {checks.map((check) => (
                    <SummaryRow
                        key={check.id}
                        href={checkShow.url({ site: site.id, check: check.id })}
                        badge={badge(check)}
                    >
                        <span className="block font-medium break-words">
                            {headline(check)}
                        </span>
                        <span className="mt-0.5 block text-xs text-muted-foreground">
                            {t(check.label_key)}
                            {check.open_incident_started_at &&
                                ` · ${t('Since {{time}}', { time: format.monitorTime(check.open_incident_started_at, 'since').label })}`}
                        </span>
                    </SummaryRow>
                ))}
            </SummaryList>
        </Card>
    );
}
