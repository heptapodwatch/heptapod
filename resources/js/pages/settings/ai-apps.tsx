import { Head, useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { AiConnectionsList } from '@/components/ai-connections-list';
import { CopyButton } from '@/components/copy-button';
import {
    FormActions,
    FormSaveStatus,
    FormSecondaryAction,
    FormSection,
} from '@/components/form-section';
import { PageHeader } from '@/components/page-header';
import { SectionHeading } from '@/components/section-heading';
import { TextLink } from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { CheckboxField } from '@/components/ui/checkbox';
import { update } from '@/routes/settings/ai-apps';
import 'virtual:page-catalog/settings';

const guideUrl = 'https://heptapod.watch/docs/reference/ai-apps/';

/** Settings › AI apps: the address to connect one, the connected ones, and for Owners whether any may connect. */
export default function AiApps({
    enabled,
    mcp_url,
    everyone,
    connections,
    connections_pagination,
    unused_days,
}: Heptapod.Data.Ui.AiAppsPageData) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    return (
        <>
            <Head title={t('ai_apps.title')} />
            <PageHeader
                title={t('ai_apps.title')}
                description={t('pages.ai_apps.description')}
            />
            <div className="space-y-6">
                <section className="space-y-2 rounded-lg border p-4">
                    <SectionHeading>
                        {t('ai_apps.connect.title')}
                    </SectionHeading>
                    {mcp_url === null ? (
                        <p className="text-sm text-muted-foreground">
                            {t('ai_apps.connect.off')}
                        </p>
                    ) : (
                        <>
                            <p className="text-sm text-muted-foreground">
                                {t('ai_apps.connect.description')}{' '}
                                <TextLink external href={guideUrl}>
                                    {t('ai_apps.connect.guide')}
                                </TextLink>
                            </p>
                            <div className="flex min-w-0 items-center gap-2">
                                <code className="min-w-0 font-mono text-xs break-all select-all">
                                    {mcp_url}
                                </code>
                                <CopyButton value={mcp_url} inline />
                            </div>
                        </>
                    )}
                </section>
                <AiConnectionsList
                    connections={connections}
                    pagination={connections_pagination}
                    everyone={everyone}
                    enabled={enabled}
                    unusedDays={unused_days}
                    canShowEveryone={auth.canManageInstance}
                />
            </div>
            {auth.canManageInstance && (
                <AllowAiConnections enabled={enabled} everyone={everyone} />
            )}
        </>
    );
}

function AllowAiConnections({
    enabled,
    everyone,
}: {
    enabled: boolean;
    everyone: boolean;
}) {
    const { t } = useTranslation();
    const form = useForm({ ai_connections: enabled });
    return (
        <form
            noValidate
            id="ai-apps-form"
            aria-busy={form.processing}
            className="mt-6 border-t"
            onSubmit={(event) => {
                event.preventDefault();
                const query = everyone ? { show: 'everyone' } : undefined;
                form.patch(update.url({ query }), {
                    preserveScroll: true,
                    onSuccess: () => form.setDefaults(),
                });
            }}
        >
            <FormSection
                title={t('ai_apps.allow.title')}
                description={t('ai_apps.allow.description')}
            >
                <CheckboxField
                    checked={form.data.ai_connections}
                    disabled={form.processing}
                    onCheckedChange={(checked) =>
                        form.setData('ai_connections', checked === true)
                    }
                    description={t('ai_apps.allow.consequence')}
                >
                    {t('ai_apps.allow.label')}
                </CheckboxField>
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
                    form="ai-apps-form"
                    disabled={!form.isDirty || form.processing}
                >
                    {t('Save')}
                </Button>
            </FormActions>
        </form>
    );
}
