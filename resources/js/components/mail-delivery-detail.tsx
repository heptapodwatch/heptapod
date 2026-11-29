import { router } from '@inertiajs/react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { ConfirmDialog, confirmVisit } from '@/components/confirm-dialog';
import { CopyButton } from '@/components/copy-button';
import { EvidenceFacts } from '@/components/evidence-facts';
import {
    LastMailTime,
    MailVerdicts,
} from '@/components/mail-delivery-verdicts';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { rotate } from '@/routes/sites/checks/mail-address';

// The snippets are rarely opened, so their dialog loads on first use.
const MailDeliverySnippets = lazy(
    () => import('@/components/mail-delivery-snippets'),
);

/** The mail delivery check: its canary address, the last mail with its verdicts, and the setup for the sending app. */
export function MailDeliveryDetail({
    page,
    history,
}: {
    page: {
        can_run: boolean;
        site: Pick<Heptapod.Data.Ui.SiteRowData, 'id'>;
        check: Pick<Heptapod.Data.Ui.CheckStripData, 'id'>;
    };
    history: Heptapod.Addons.MailDelivery.MailDeliveryDetailData;
}) {
    const { t } = useTranslation();
    const mail = history.last_mail;
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('checks.mail_delivery.label')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4 text-sm">
                <EvidenceFacts
                    rows={[
                        {
                            label: t('mail_delivery.address'),
                            mono: history.address !== null,
                            value:
                                history.address === null ? (
                                    <span className="text-muted-foreground">
                                        {t('mail_delivery.no_address')}
                                    </span>
                                ) : (
                                    <span className="inline-flex max-w-full items-center gap-1">
                                        <span
                                            data-mail-address
                                            className="min-w-0 break-all"
                                        >
                                            {history.address}
                                        </span>
                                        {page.can_run && (
                                            <CopyButton
                                                value={history.address}
                                                iconLabel={t(
                                                    'mail_delivery.copy_address',
                                                )}
                                                variant="ghost"
                                                size="icon-xs"
                                            />
                                        )}
                                    </span>
                                ),
                        },
                        {
                            label: t('mail_delivery.last_mail'),
                            mono: mail !== null,
                            value:
                                mail === null ? (
                                    t('mail_delivery.no_mail_yet')
                                ) : (
                                    <LastMailTime mail={mail} />
                                ),
                        },
                        {
                            label: t('mail_delivery.expected_by'),
                            mono: true,
                            value: history.expected_by ? (
                                <AbsoluteTime value={history.expected_by} />
                            ) : (
                                '—'
                            ),
                        },
                        ...(mail === null
                            ? []
                            : [
                                  {
                                      label: t('mail_delivery.authentication'),
                                      hint: t(
                                          'mail_delivery.authentication_hint',
                                      ),
                                      value: (
                                          <>
                                              <MailVerdicts mail={mail} />
                                              {history.explanation.length >
                                                  0 && (
                                                  <p
                                                      data-mail-explanation
                                                      className="mt-2"
                                                  >
                                                      {history.explanation
                                                          .map((sentence) =>
                                                              t(
                                                                  sentence.key,
                                                                  sentence.params,
                                                              ),
                                                          )
                                                          .join(' ')}
                                                  </p>
                                              )}
                                          </>
                                      ),
                                  },
                              ]),
                    ]}
                />
                {page.can_run && history.address !== null && (
                    <div className="flex flex-wrap gap-2">
                        <RotateAddress
                            url={rotate.url({
                                site: page.site.id,
                                check: page.check.id,
                            })}
                        />
                        <SetupSnippets address={history.address} />
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function SetupSnippets({ address }: { address: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                {t('mail_delivery.show_setup')}
            </Button>
            {open && (
                <Suspense fallback={null}>
                    <MailDeliverySnippets
                        address={address}
                        onClose={() => setOpen(false)}
                    />
                </Suspense>
            )}
        </>
    );
}

/** Rotating kills the old address, so the confirmation is destructive. */
function RotateAddress({ url }: { url: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                {t('mail_delivery.rotate')}
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                destructive
                title={t('mail_delivery.rotate_title')}
                description={t('mail_delivery.rotate_description')}
                confirmLabel={t('mail_delivery.rotate')}
                onConfirm={() =>
                    confirmVisit((callbacks) =>
                        router.post(
                            url,
                            {},
                            { preserveScroll: true, ...callbacks },
                        ),
                    )
                }
            />
        </>
    );
}
