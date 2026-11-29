import { useTranslation } from 'react-i18next';
import { AbsoluteTime } from '@/components/absolute-time';
import { EvidenceFacts } from '@/components/evidence-facts';
import { StatusDot, statusBadgeClass } from '@/components/monitoring';
import { Badge } from '@/components/ui/badge';
import { useFormat } from '@/hooks/use-format';
import { cn } from '@/lib/utils';
import type { SiteState } from '@/types/monitoring';

type LastMail = NonNullable<
    Heptapod.Addons.MailDelivery.MailDeliveryDetailData['last_mail']
>;

/** The relay's protocol words for SPF, DKIM and DMARC results other than pass and fail, shown as recorded. */
const otherVerdicts = ['softfail', 'neutral', 'temperror', 'permerror'];

/** The relay reports at most this many DKIM signatures (docs/checks/mail-delivery.md); a list this long may be cut. */
const maxDkimSignatures = 10;

/** When the last mail arrived and how long it took after its Date header. */
export function LastMailTime({ mail }: { mail: LastMail }) {
    const { t } = useTranslation();
    const format = useFormat();
    return (
        <>
            <AbsoluteTime value={mail.received_at} />
            {mail.delay_seconds !== null &&
                ` · ${t('mail_delivery.delay', {
                    duration: format.duration(mail.delay_seconds),
                })}`}
        </>
    );
}

/**
 * SPF, DKIM and DMARC of the last mail as the receiving server reported them, each with the domain it was checked for:
 * SPF the envelope sender's, every DKIM signature its signing domain, DMARC the sender domain and the domain's policy.
 * Only reported facts; a relay without domains shows the results alone.
 */
export function MailVerdicts({ mail }: { mail: LastMail }) {
    const { t } = useTranslation();
    // One chip per signature only for a list that is complete and accounts for the overall DKIM verdict; never a partial one.
    const signatures = mail.dkim_domains ?? [];
    const perSignature =
        signatures.length > 0 &&
        signatures.length < maxDkimSignatures &&
        signatures.some((signature) => signature.verdict === mail.dkim);
    return (
        <span className="flex flex-wrap gap-1.5">
            <VerdictChip
                method="SPF"
                verdict={mail.spf}
                domain={mail.spf_domain}
            />
            {!perSignature ? (
                <VerdictChip method="DKIM" verdict={mail.dkim} />
            ) : (
                signatures.map((signature, index) => (
                    <VerdictChip
                        key={index}
                        method="DKIM"
                        verdict={signature.verdict}
                        domain={signature.domain}
                    />
                ))
            )}
            <VerdictChip
                method="DMARC"
                verdict={mail.dmarc}
                domain={mail.from_domain}
                policy={
                    mail.dmarc_policy
                        ? t('mail_delivery.policy', {
                              policy: mail.dmarc_policy,
                          })
                        : null
                }
            />
        </span>
    );
}

/** Pass is OK, fail a Warning; none, a missing or an unknown value is "Not reported", never a failure. */
function VerdictChip({
    method,
    verdict,
    domain,
    policy,
}: {
    method: string;
    verdict: string | null;
    domain?: string | null;
    policy?: string | null;
}) {
    const { t } = useTranslation();
    const state: SiteState =
        verdict === 'pass' ? 'ok' : verdict === 'fail' ? 'warning' : 'pending';
    const reported =
        verdict === 'pass' ||
        verdict === 'fail' ||
        (verdict !== null && otherVerdicts.includes(verdict));
    const word =
        verdict === 'pass'
            ? t('mail_delivery.pass')
            : verdict === 'fail'
              ? t('mail_delivery.fail')
              : reported
                ? verdict
                : t('mail_delivery.not_reported');
    return (
        <Badge
            variant="outline"
            data-verdict={reported ? verdict : 'none'}
            // A long domain wraps inside the chip instead of being cut off.
            className={cn(
                statusBadgeClass[state],
                'h-auto max-w-full whitespace-normal',
            )}
        >
            <span aria-hidden className="inline-flex">
                <StatusDot state={state} />
            </span>
            <span>
                <span className="font-mono">{method}</span> {word}
                {domain && (
                    <span className="font-mono break-all"> · {domain}</span>
                )}
                {policy && ` · ${policy}`}
            </span>
        </Badge>
    );
}

/** The overview card's body: the last mail and its verdicts, or that none has arrived yet. */
export default function MailDeliveryLastMail({
    mail,
}: {
    mail: LastMail | null;
}) {
    const { t } = useTranslation();
    return mail ? (
        <EvidenceFacts
            rows={[
                {
                    label: t('mail_delivery.last_mail'),
                    mono: true,
                    value: <LastMailTime mail={mail} />,
                },
                {
                    label: t('mail_delivery.authentication'),
                    value: <MailVerdicts mail={mail} />,
                },
            ]}
        />
    ) : (
        <p className="text-sm text-muted-foreground">
            {t('mail_delivery.no_mail_yet')}
        </p>
    );
}
