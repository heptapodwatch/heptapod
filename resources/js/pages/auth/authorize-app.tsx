import { useState } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ActionNoteSlot } from '@/components/action-note-slot';
import InputError, { fieldErrorProps } from '@/components/input-error';
import { SearchCombobox } from '@/components/search-combobox';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RadioCards } from '@/components/ui/radio-cards';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { ViewerTimezoneProvider } from '@/hooks/use-viewer-timezone';
import LoginLayout from '@/layouts/auth/login-layout';
import { approve } from '@/routes/passport/authorizations';

type Props = Heptapod.Data.Ui.OAuthConsentPageData;

/**
 * Whether an AI app may use this account. The answer redirects to the app's own address (another origin or a port on
 * this machine), which an Inertia visit cannot follow, so both buttons submit a plain form.
 */
export default function AuthorizeApp({
    app_name,
    redirect_uri,
    account,
    has_clients,
    servers_available,
    manages,
    access: initialAccess,
    reach: initialReach,
    auth_token,
    csrf_token,
    instance,
}: Props) {
    const { t } = useTranslation();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [access, setAccess] = useState<'read' | 'write'>(
        initialAccess === 'write' ? 'write' : 'read',
    );
    const [reach, setReach] = useState<'all' | 'client'>(
        initialReach === 'client' ? 'client' : 'all',
    );
    const [clientId, setClientId] = useState('');
    const [answered, setAnswered] = useState(false);
    const missingClient = reach === 'client' && !clientId;
    const facts = [
        { label: t('oauth.consent.app'), value: app_name },
        { label: t('oauth.consent.redirect'), value: redirect_uri, mono: true },
        { label: t('Account'), value: account },
    ];
    const tokens = (
        <>
            <Input type="hidden" name="_token" value={csrf_token} />
            <Input type="hidden" name="auth_token" value={auth_token} />
        </>
    );
    return (
        <>
            <Head title={t('oauth.consent.title')} />

            <header className="flex flex-col gap-1">
                <h1>{t('oauth.consent.title')}</h1>
                <p className="text-sm leading-[1.45] break-words text-muted-foreground">
                    {t('oauth.consent.description', { instance })}
                </p>
            </header>

            <dl className="grid gap-3 rounded-lg border p-3 text-sm">
                {facts.map(({ label, value, mono }) => (
                    <div key={label} className="grid gap-0.5">
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd
                            className={
                                mono
                                    ? 'font-mono text-xs break-all'
                                    : 'font-medium break-words'
                            }
                        >
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>

            <form
                noValidate
                method="post"
                action={approve.url()}
                onSubmit={() => setAnswered(true)}
                className="grid min-w-0 gap-[22px]"
            >
                {tokens}
                <Input type="hidden" name="access" value={access} />
                <Input type="hidden" name="reach" value={reach} />
                {reach === 'client' && (
                    <Input type="hidden" name="client_id" value={clientId} />
                )}
                <div className="grid gap-1.5">
                    <Label id="access-label">{t('oauth.consent.access')}</Label>
                    <RadioCards
                        labelledBy="access-label"
                        value={access}
                        onChange={setAccess}
                        options={[
                            {
                                value: 'read',
                                label: t('oauth.access.read'),
                                description: t('oauth.access.read.description'),
                            },
                            {
                                value: 'write',
                                label: t('oauth.access.write'),
                                description: t(
                                    manages
                                        ? 'oauth.access.write.manager'
                                        : 'oauth.access.write.member',
                                ),
                            },
                        ]}
                        invalid={!!errors.access}
                        describedBy={
                            fieldErrorProps('access', errors.access)[
                                'aria-describedby'
                            ]
                        }
                    />
                    <InputError field="access" message={errors.access} />
                </div>
                <div className="grid gap-1.5">
                    <Label id="reach-label">{t('oauth.consent.reach')}</Label>
                    <RadioGroup
                        orientation="vertical"
                        aria-labelledby="reach-label"
                        value={reach}
                        onValueChange={(value) =>
                            setReach(value as 'all' | 'client')
                        }
                    >
                        <RadioGroupItem value="all">
                            {t('oauth.reach.all')}
                        </RadioGroupItem>
                        <RadioGroupItem value="client" disabled={!has_clients}>
                            {t('oauth.reach.client')}
                        </RadioGroupItem>
                    </RadioGroup>
                    {reach === 'client' && (
                        <>
                            <Label htmlFor="client">{t('Client')}</Label>
                            <SearchCombobox
                                kind="clients"
                                scope={{ archived: true }}
                                id="client"
                                value={clientId}
                                invalid={!!errors.client_id}
                                describedBy={
                                    fieldErrorProps('client', errors.client_id)[
                                        'aria-describedby'
                                    ]
                                }
                                onValueChange={setClientId}
                            />
                            <InputError
                                field="client"
                                message={errors.client_id}
                            />
                            {servers_available && (
                                <p className="text-xs text-muted-foreground">
                                    {t('oauth.reach.no_servers')}
                                </p>
                            )}
                        </>
                    )}
                </div>
                <Alert tone="info">
                    <AlertDescription className="space-y-2">
                        <p>{t('oauth.consent.provider_notice')}</p>
                        {access === 'write' && (
                            <p>{t('oauth.consent.write_notice')}</p>
                        )}
                    </AlertDescription>
                </Alert>
                <div className="grid gap-2">
                    <Button
                        type="submit"
                        className="w-full"
                        disabled={answered || missingClient}
                        aria-describedby="allow-note"
                    >
                        {t('oauth.consent.allow')}
                    </Button>
                    <Button
                        type="submit"
                        form="deny"
                        variant="outline"
                        className="w-full"
                        disabled={answered}
                    >
                        {t('oauth.consent.deny')}
                    </Button>
                    <ActionNoteSlot id="allow-note">
                        {missingClient && t('oauth.reach.choose')}
                    </ActionNoteSlot>
                </div>
            </form>
            <form
                noValidate
                id="deny"
                method="post"
                action={approve.url()}
                onSubmit={() => setAnswered(true)}
                className="hidden"
            >
                {tokens}
                <Input type="hidden" name="_method" value="DELETE" />
            </form>
        </>
    );
}

AuthorizeApp.layout = [ViewerTimezoneProvider, LoginLayout];
