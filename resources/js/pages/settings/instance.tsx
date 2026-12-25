import { AbsoluteTime } from '@/components/absolute-time';
import { AiConnectionsList } from '@/components/ai-connections-list';
import { SectionHeading } from '@/components/section-heading';
import {
    FormSection,
    FormActions,
    FormSaveStatus,
    FormSecondaryAction,
} from '@/components/form-section';
import { PageHeader } from '@/components/page-header';
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { toast } from 'sonner';
import { httpErrorMessage, useHttpRequest } from '@/hooks/use-http-request';
import { CopyButton } from '@/components/copy-button';
import { ShownOnceSecret } from '@/components/shown-once-secret';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { secret as canaryMailSecret } from '@/routes/settings/canary-mail';
import { useTranslation } from 'react-i18next';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { CheckboxField } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useFormat } from '@/hooks/use-format';
import { update } from '@/routes/settings/instance';
import { TextLink } from '@/components/text-link';
import {
    BrowserTimezoneHint,
    TimezoneCombobox,
} from '@/components/timezone-combobox';
import 'virtual:page-catalog/settings';

function ConfigValue({
    label,
    value,
    mono = false,
}: {
    label: string;
    value: ReactNode;
    mono?: boolean;
}) {
    return (
        <div className="min-w-0 space-y-1.5">
            <dt className="text-cell font-medium">{label}</dt>
            <dd
                className={`text-cell leading-relaxed break-words text-muted-foreground ${mono ? 'font-mono' : ''}`}
            >
                {value}
            </dd>
        </div>
    );
}

/** A new relay secret is a one-shot action outside the form; replacing a set one breaks the relay until it is updated. */
function CanaryMailSecret({
    endpoint,
    secretSet,
}: {
    endpoint: string;
    secretSet: boolean;
}) {
    const { t } = useTranslation();
    // The secret comes only in this request's response, never through the session; it stays in this component's state.
    const request = useHttpRequest<Record<string, never>, { secret: string }>();
    const [isSet, setIsSet] = useState(secretSet);
    const [secret, setSecret] = useState<string | null>(null);
    const [confirming, setConfirming] = useState(false);
    const generate = async (): Promise<boolean> => {
        try {
            const result = await request.post(canaryMailSecret.url());
            setSecret(result.secret);
            setIsSet(true);
            return true;
        } catch (error: unknown) {
            toast.error(httpErrorMessage(error, t));
            return false;
        }
    };
    const label = isSet
        ? t('instance.canary_mail.replace_secret')
        : t('instance.canary_mail.generate_secret');
    return (
        <>
            <dl className="grid gap-4 @lg/content:grid-cols-2">
                <ConfigValue
                    label={t('instance.canary_mail.endpoint')}
                    value={endpoint}
                    mono
                />
                <ConfigValue
                    label={t('instance.canary_mail.secret')}
                    value={t(isSet ? 'Configured' : 'Not configured')}
                />
            </dl>
            <Button
                type="button"
                variant="outline"
                disabled={request.processing}
                onClick={() => (isSet ? setConfirming(true) : void generate())}
            >
                {label}
            </Button>
            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                destructive
                title={t('instance.canary_mail.replace_title')}
                description={t('instance.canary_mail.replace_description')}
                confirmLabel={label}
                onConfirm={generate}
            />
            <Dialog
                open={secret !== null}
                onOpenChange={(open) => {
                    if (!open) setSecret(null);
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('instance.canary_mail.secret_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('instance.canary_mail.secret_description')}
                        </DialogDescription>
                    </DialogHeader>
                    {secret !== null && (
                        <div className="space-y-3">
                            <ShownOnceSecret
                                label={t('instance.canary_mail.secret')}
                                value={secret}
                            />
                            <CopyButton value={secret} />
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

export default function Instance({
    instancePage,
    connections,
    connections_pagination,
}: Heptapod.Data.Ui.InstancePageData) {
    const { t } = useTranslation();
    const { number } = useFormat();
    const featureToggles = (page: Heptapod.Data.Ui.InstanceSettingsData) =>
        Object.fromEntries(
            page.feature_toggles.map(({ feature, enabled }) => [
                feature,
                enabled,
            ]),
        ) as Partial<Record<Heptapod.Contracts.InstanceFeature, boolean>>;
    const form = useForm({
        name: instancePage.name,
        timezone: instancePage.timezone,
        features: featureToggles(instancePage),
        ai_connections: instancePage.ai_connections,
        canary_mail_address: instancePage.canary_mail_address ?? '',
    });

    const pendingErrorFocus = useRef(false);
    useEffect(() => {
        if (!form.processing && pendingErrorFocus.current) {
            document.getElementById('instance-name')?.focus();
            pendingErrorFocus.current = false;
        }
    }, [form.processing, form.errors]);
    const configured = (value: boolean) =>
        t(value ? 'Configured' : 'Not configured');
    const retention = instancePage.retention;
    const lastPing = instancePage.last_external_ping;

    return (
        <>
            <Head title={t('General')} />
            <PageHeader
                title={t('General')}
                description={t('pages.instance.description')}
            />
            <form
                noValidate
                id="instance-settings-form"
                aria-busy={form.processing}
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    // Only the toggles changed here are sent: another Owner may have switched the others since this page loaded,
                    // and a hidden toggle (the environment's hard off) is never changed.
                    const loaded = featureToggles(instancePage);
                    form.transform(
                        ({
                            features,
                            ai_connections,
                            canary_mail_address,
                            ...data
                        }) => {
                            if (ai_connections !== instancePage.ai_connections)
                                Object.assign(data, { ai_connections });
                            // The canary address is sent only while mail delivery shows its section.
                            if (instancePage.canary_mail_endpoint !== null) {
                                Object.assign(data, { canary_mail_address });
                            }
                            const changed = Object.fromEntries(
                                Object.entries(features).filter(
                                    ([feature, enabled]) =>
                                        loaded[
                                            feature as Heptapod.Contracts.InstanceFeature
                                        ] !== enabled,
                                ),
                            );
                            return Object.keys(changed).length > 0
                                ? { ...data, features: changed }
                                : data;
                        },
                    );
                    form.patch(update.url(), {
                        preserveScroll: true,
                        onSuccess: ({ props }) => {
                            const page =
                                props.instancePage as Heptapod.Data.Ui.InstanceSettingsData;
                            const saved = {
                                name: page.name,
                                timezone: page.timezone,
                                features: featureToggles(page),
                                ai_connections: page.ai_connections,
                                canary_mail_address:
                                    page.canary_mail_address ?? '',
                            };
                            form.setDefaults(saved);
                            form.setData(saved);
                        },
                        onError: () => {
                            pendingErrorFocus.current = true;
                        },
                    });
                }}
            >
                <FormSection
                    title={t('Identity')}
                    description={t(
                        'The instance name identifies this installation.',
                    )}
                >
                    <div className="grid gap-4 @lg/content:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="instance-name">{t('Name')}</Label>
                            <Input
                                id="instance-name"
                                name="name"
                                required
                                value={form.data.name}
                                disabled={form.processing}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                aria-invalid={!!form.errors.name}
                                aria-describedby={
                                    form.errors.name
                                        ? 'instance-name-error'
                                        : undefined
                                }
                            />
                            <InputError
                                id="instance-name-error"
                                message={form.errors.name}
                            />
                        </div>
                        <dl>
                            <ConfigValue
                                label={t('Address')}
                                value={instancePage.url}
                                mono
                            />
                        </dl>
                    </div>
                </FormSection>
                <FormSection
                    title={t('Timezone')}
                    description={t(
                        'Team channels and everything without its own timezone use this one.',
                    )}
                    detail={t(
                        'Members, clients and channels can choose their own timezone. New members start with their browser timezone.',
                    )}
                >
                    <div className="space-y-4">
                        <BrowserTimezoneHint
                            onDefault={instancePage.timezone === 'UTC'}
                            current={instancePage.timezone}
                            draft={form.data.timezone}
                            timezones={instancePage.timezones}
                            onUse={(zone) => form.setData('timezone', zone)}
                        />
                        <div className="grid gap-4 @lg/content:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="instance-timezone">
                                    {t('Timezone')}
                                </Label>
                                <TimezoneCombobox
                                    id="instance-timezone"
                                    timezones={instancePage.timezones}
                                    value={form.data.timezone}
                                    onValueChange={(value) =>
                                        form.setData('timezone', value)
                                    }
                                    disabled={form.processing}
                                    invalid={!!form.errors.timezone}
                                    describedBy={
                                        form.errors.timezone
                                            ? 'instance-timezone-error'
                                            : undefined
                                    }
                                />
                                <InputError
                                    id="instance-timezone-error"
                                    message={form.errors.timezone}
                                />
                            </div>
                        </div>
                    </div>
                </FormSection>
                <FormSection
                    title={t('instance.ai_connections.title')}
                    description={t('instance.ai_connections.description')}
                >
                    <CheckboxField
                        checked={form.data.ai_connections}
                        disabled={form.processing}
                        onCheckedChange={(checked) =>
                            form.setData('ai_connections', checked === true)
                        }
                        description={t('instance.ai_connections.consequence')}
                    >
                        {t('instance.ai_connections.label')}
                    </CheckboxField>
                    <AiConnectionsList
                        connections={connections}
                        pagination={connections_pagination}
                        enabled={instancePage.ai_connections}
                    />
                </FormSection>
                {instancePage.feature_toggles.length > 0 && (
                    <FormSection
                        title={t('instance.experimental.title')}
                        description={t('instance.experimental.description')}
                    >
                        {instancePage.feature_toggles.map((toggle) => (
                            <CheckboxField
                                key={toggle.feature}
                                checked={
                                    form.data.features[toggle.feature] === true
                                }
                                disabled={form.processing}
                                onCheckedChange={(checked) =>
                                    form.setData('features', {
                                        ...form.data.features,
                                        [toggle.feature]: checked === true,
                                    })
                                }
                                description={t(toggle.description_key)}
                            >
                                {t(toggle.label_key)}
                            </CheckboxField>
                        ))}
                    </FormSection>
                )}
                {instancePage.canary_mail_endpoint !== null && (
                    <FormSection
                        title={t('instance.canary_mail.title')}
                        description={t('instance.canary_mail.description')}
                        detail={t('instance.canary_mail.detail')}
                    >
                        <div className="space-y-4">
                            <div className="grid gap-4 @lg/content:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="instance-canary-mail-address">
                                        {t('instance.canary_mail.address')}
                                    </Label>
                                    <Input
                                        id="instance-canary-mail-address"
                                        name="canary_mail_address"
                                        type="email"
                                        autoComplete="off"
                                        placeholder="canary@example.com"
                                        className="font-mono"
                                        value={form.data.canary_mail_address}
                                        disabled={form.processing}
                                        onChange={(event) =>
                                            form.setData(
                                                'canary_mail_address',
                                                event.target.value,
                                            )
                                        }
                                        aria-invalid={
                                            !!form.errors.canary_mail_address
                                        }
                                        aria-describedby={
                                            form.errors.canary_mail_address
                                                ? 'instance-canary-mail-address-error'
                                                : 'instance-canary-mail-address-hint'
                                        }
                                    />
                                    <InputError
                                        id="instance-canary-mail-address-error"
                                        message={
                                            form.errors.canary_mail_address
                                        }
                                    />
                                    <p
                                        id="instance-canary-mail-address-hint"
                                        className="text-xs text-muted-foreground"
                                    >
                                        {t('instance.canary_mail.address_hint')}
                                    </p>
                                </div>
                            </div>
                            <CanaryMailSecret
                                endpoint={instancePage.canary_mail_endpoint}
                                secretSet={instancePage.canary_mail_secret_set}
                            />
                        </div>
                    </FormSection>
                )}
                <FormSection
                    title={t('Defaults for new sites')}
                    description={t('Existing sites keep their settings.')}
                    detail={t(
                        'Defaults are defined by each check, not editable here.',
                    )}
                >
                    <dl>
                        <ConfigValue
                            label={t('Source')}
                            value={t(instancePage.defaults.source)}
                        />
                    </dl>
                </FormSection>
                <FormSection
                    title={t('Backup retention')}
                    description={t('Read-only backup cleanup policy.')}
                    detail={t(
                        'These values do not describe monitoring history retention.',
                    )}
                >
                    <dl className="grid gap-4 @lg/content:grid-cols-3">
                        <ConfigValue
                            label={t('All backups')}
                            value={t('{{count}} days', {
                                count: retention.keep_all_backups_for_days,
                                formattedCount: number(
                                    retention.keep_all_backups_for_days,
                                ),
                            })}
                        />
                        <ConfigValue
                            label={t('Daily backups')}
                            value={t('{{count}} days', {
                                count: retention.keep_daily_backups_for_days,
                                formattedCount: number(
                                    retention.keep_daily_backups_for_days,
                                ),
                            })}
                        />
                        <ConfigValue
                            label={t('Weekly backups')}
                            value={t('{{count}} weeks', {
                                count: retention.keep_weekly_backups_for_weeks,
                                formattedCount: number(
                                    retention.keep_weekly_backups_for_weeks,
                                ),
                            })}
                        />
                        <ConfigValue
                            label={t('Monthly backups')}
                            value={t('{{count}} months', {
                                count: retention.keep_monthly_backups_for_months,
                                formattedCount: number(
                                    retention.keep_monthly_backups_for_months,
                                ),
                            })}
                        />
                        <ConfigValue
                            label={t('Yearly backups')}
                            value={t('{{count}} years', {
                                count: retention.keep_yearly_backups_for_years,
                                formattedCount: number(
                                    retention.keep_yearly_backups_for_years,
                                ),
                            })}
                        />
                        <ConfigValue
                            label={t('Backup size limit')}
                            value={
                                retention.delete_oldest_backups_when_using_more_megabytes_than ===
                                null
                                    ? t('Unlimited')
                                    : t(':count MB', {
                                          count: number(
                                              retention.delete_oldest_backups_when_using_more_megabytes_than,
                                          ),
                                      })
                            }
                        />
                    </dl>
                </FormSection>
                <FormSection
                    title={t('Watch the watcher')}
                    description={t('If this server stops, it cannot tell you.')}
                    detail={t('Use a watchdog outside this server.')}
                >
                    <div className="space-y-4">
                        <dl className="space-y-4">
                            <ConfigValue
                                label={t('Outbound heartbeat')}
                                value={configured(
                                    instancePage.heartbeat_configured,
                                )}
                            />
                            <ConfigValue
                                label={t('Last successful heartbeat')}
                                value={
                                    lastPing === null ? (
                                        t('No successful heartbeat recorded')
                                    ) : (
                                        <AbsoluteTime value={lastPing} />
                                    )
                                }
                            />
                        </dl>
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Configure INSTANCE_HEARTBEAT_URL in the environment. The destination URL is not exposed here.',
                            )}
                        </p>
                        <div className="space-y-1.5">
                            <SectionHeading level={3}>
                                {t('Health URL for polling')}
                            </SectionHeading>
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Laravel application health endpoint. This is not a scheduler or worker status check.',
                                )}
                            </p>
                            <TextLink
                                external
                                url
                                className="block rounded-lg border bg-card px-3.5 py-3 text-xs"
                                href={instancePage.health_url}
                            >
                                {instancePage.health_url}
                            </TextLink>
                        </div>
                    </div>
                </FormSection>
                <FormActions
                    status={
                        <FormSaveStatus
                            dirty={form.isDirty}
                            processing={form.processing}
                        />
                    }
                >
                    <FormSecondaryAction
                        disabled={!form.isDirty || form.processing}
                        onClick={() => form.resetAndClearErrors()}
                    >
                        {t('Discard')}
                    </FormSecondaryAction>
                    <Button
                        type="submit"
                        form="instance-settings-form"
                        disabled={!form.isDirty || form.processing}
                    >
                        {t('Save')}
                    </Button>
                </FormActions>
            </form>
        </>
    );
}
