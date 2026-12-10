import { ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { rowTargetClass } from '@/components/entity-link';
import { Link } from '@/components/link';
import { StatusBadge } from '@/components/monitoring';
import { SectionHeading } from '@/components/section-heading';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { useCheckHeadline } from '@/hooks/use-check-headline';
import { useFormat } from '@/hooks/use-format';
import { byAttention, needsAttention } from '@/layouts/site-sections-layout';
import { checkState, isSnoozed } from '@/lib/status';
import { cn } from '@/lib/utils';
import { show as checkShow } from '@/routes/sites/checks';

/**
 * What needs attention on a site, in words: one row per check with its state, its headline and since when. The rail
 * lists the same checks with their short state; this says what is wrong. Nothing renders while every check is fine.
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
    const checks = site.checks
        .filter((check) => check.enabled && needsAttention(check))
        .toSorted(byAttention);
    if (checks.length === 0) return null;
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
            <ul className="divide-y divide-border-soft">
                {checks.map((check) => (
                    <li key={check.id}>
                        {/* The row body does not prefetch; the rail entry of the same check does. */}
                        <Link
                            href={checkShow.url({
                                site: site.id,
                                check: check.id,
                            })}
                            prefetch={false}
                            className={cn(
                                rowTargetClass,
                                'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3',
                            )}
                        >
                            <span className="shrink-0 sm:w-28">
                                <StatusBadge
                                    state={checkState(check)}
                                    snoozed={isSnoozed(check, now)}
                                />
                            </span>
                            <span className="min-w-0 flex-1 basis-48 space-y-0.5">
                                <span className="block font-medium break-words">
                                    {headline(check)}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {t(check.label_key)}
                                    {check.open_incident_started_at &&
                                        ` · ${t('Since {{time}}', { time: format.monitorTime(check.open_incident_started_at, 'since').label })}`}
                                </span>
                            </span>
                            <ChevronRight
                                aria-hidden
                                className="size-4 shrink-0 text-muted-foreground"
                            />
                        </Link>
                    </li>
                ))}
            </ul>
        </Card>
    );
}
