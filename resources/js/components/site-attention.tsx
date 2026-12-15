import { useTranslation } from 'react-i18next';
import { StatusBadge } from '@/components/monitoring';
import { SectionHeading } from '@/components/section-heading';
import { SummaryList, SummaryRow } from '@/components/summary-row';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { useCheckHeadline } from '@/hooks/use-check-headline';
import { useDeployTitle } from '@/hooks/use-deploy-text';
import { useFormat } from '@/hooks/use-format';
import {
    attentionChecks,
    attentionLabel,
    attentionState,
    deployAttention,
} from '@/lib/attention';
import { isSnoozed } from '@/lib/status';
import { settings as siteSettings } from '@/routes/sites';
import { show as checkShow } from '@/routes/sites/checks';

/**
 * What needs attention on a site, in words: a failed or unfinished deploy first, then one row per check with its state,
 * its headline and since when. The rail lists the same checks with their short state; this says what is wrong. Nothing
 * renders while every check and the last deploy are fine, or while the site is paused or in maintenance: a silenced site
 * needs nobody, as on Status and Sites.
 */
export function SiteAttention({
    site,
}: {
    site: Heptapod.Data.Ui.SiteRowData;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const headline = useCheckHeadline();
    const deployTitle = useDeployTitle();
    const now = Date.now();
    const checks = attentionChecks(site, site.checks);
    const deploy = deployAttention(site);
    if (checks.length === 0 && !deploy) return null;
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
    // The deploy marks sit on the uptime check's response-time chart; without one, the site's settings hold its deploys.
    const uptime = site.checks.find((check) => check.key === 'uptime');
    return (
        <Card className="overflow-hidden" data-site-attention>
            <CardHeader>
                <CardTitle>
                    <SectionHeading>{t('Needs attention')}</SectionHeading>
                    <span className="font-mono text-xs text-muted-foreground tabular-nums">
                        {format.number(checks.length + (deploy ? 1 : 0))}
                    </span>
                </CardTitle>
            </CardHeader>
            <SummaryList>
                {deploy && (
                    <SummaryRow
                        href={
                            uptime
                                ? checkShow.url({
                                      site: site.id,
                                      check: uptime.id,
                                  })
                                : siteSettings.url(site.id)
                        }
                        badge={
                            <StatusBadge
                                state={
                                    deploy.status === 'failed'
                                        ? 'failed'
                                        : 'warning'
                                }
                            />
                        }
                    >
                        <span
                            className="block font-medium break-words"
                            data-deploy-attention={deploy.status}
                        >
                            {t(`deploys.status.${deploy.status}`)}
                        </span>
                        <span className="mt-0.5 block text-xs break-words text-muted-foreground">
                            {[
                                deployTitle(deploy),
                                format.monitorTime(deploy.started_at).label,
                                deploy.message,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                    </SummaryRow>
                )}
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
