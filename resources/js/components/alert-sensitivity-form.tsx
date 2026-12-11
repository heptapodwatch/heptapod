import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import {
    AlertSensitivityOptions,
    draftOf,
    inheritedDraft,
    sensitivityChoice,
    sensitivityLabel,
    validSensitivity,
    type Sensitivity,
    type SensitivityBounds,
    type SensitivityDraft,
} from '@/components/alert-sensitivity-options';
import { SettingSummary } from '@/components/setting-summary';
import { SheetForm } from '@/components/sheet-form';
import { Sheet } from '@/components/ui/sheet';
import { update as updateTeam } from '@/routes/settings/alerts';
import { update as updateSite } from '@/routes/sites';

type SensitivityProps = {
    saved: Sensitivity;
    presets: Sensitivity[];
    bounds: SensitivityBounds;
};

/** One sheet for the team default and a site's override; a site also offers "Team default · …" first. */
function AlertSensitivitySheet({
    saved,
    presets,
    bounds,
    site,
    onClose,
}: SensitivityProps & {
    site?: { id: number; team: Sensitivity };
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm<SensitivityDraft>(
        saved.inherited ? inheritedDraft : draftOf(saved),
    );
    const valid =
        sensitivityChoice(form.data, presets) === 'inherit' ||
        validSensitivity(form.data, bounds, saved.alert_after_minutes);
    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) onClose();
            }}
        >
            <SheetForm
                title={t('alert_sensitivity.title')}
                description={t(
                    site
                        ? 'alert_sensitivity.site_intro'
                        : 'alert_sensitivity.intro',
                )}
                detail={site ? undefined : t('alert_sensitivity.intro_detail')}
                aria-busy={form.processing}
                onSubmit={() => {
                    const options = {
                        preserveScroll: true,
                        onSuccess: onClose,
                    };
                    if (site) form.patch(updateSite.url(site.id), options);
                    else form.put(updateTeam.url(), options);
                }}
                actions={{
                    kind: 'edit',
                    dirty: form.isDirty,
                    valid,
                    busy: form.processing,
                    pendingLabel: form.processing ? t('Saving…') : undefined,
                    onCancel: onClose,
                }}
            >
                <AlertSensitivityOptions
                    value={form.data}
                    savedMinutes={saved.alert_after_minutes}
                    bounds={bounds}
                    team={site?.team}
                    presets={presets}
                    onChange={(value) => form.setData(value)}
                    errors={form.errors}
                    disabled={form.processing}
                />
            </SheetForm>
        </Sheet>
    );
}

/** The team default as one sentence; Owners and Admins change it in the sheet, everyone else reads it. */
export function TeamAlertSensitivity({
    canChange,
    ...props
}: SensitivityProps & { canChange: boolean }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const { saved } = props;
    return (
        <>
            <SettingSummary
                onChange={canChange ? () => setOpen(true) : undefined}
            >
                <p>
                    {saved.preset
                        ? t('alert_sensitivity.summary', {
                              preset: sensitivityLabel(saved, t),
                              consequence: t(
                                  `alert_sensitivity.preset.${saved.preset}.consequence`,
                              ),
                          })
                        : sensitivityLabel(saved, t)}
                </p>
                {!canChange && (
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t('alert_sensitivity.set_by_team')}
                    </p>
                )}
            </SettingSummary>
            {open && (
                <AlertSensitivitySheet
                    {...props}
                    onClose={() => setOpen(false)}
                />
            )}
        </>
    );
}

export function SiteAlertSensitivity({
    siteId,
    team,
    ...props
}: SensitivityProps & { siteId: number; team: Sensitivity }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const { saved } = props;
    return (
        <>
            <SettingSummary onChange={() => setOpen(true)}>
                {saved.inherited
                    ? t('alert_sensitivity.team_default', {
                          preset: sensitivityLabel(saved, t),
                      })
                    : t('alert_sensitivity.override', {
                          preset: sensitivityLabel(saved, t),
                      })}
            </SettingSummary>
            {open && (
                <AlertSensitivitySheet
                    {...props}
                    site={{ id: siteId, team }}
                    onClose={() => setOpen(false)}
                />
            )}
        </>
    );
}
