<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Pdp\CannotProcessHost;
use Pdp\Domain;
use Pdp\PublicSuffixList;

/**
 * Why SPF, DKIM or DMARC failed on the last mail, from the receiving server's results and the domains they were checked
 * for. DMARC passes when SPF or DKIM passes for a domain aligned with the From domain; aligned is the relaxed rule, the
 * same registrable domain (organizational domain, RFC 7489 section 3.2) by the public suffix list.
 */
final readonly class MailAuthenticationExplanation
{
    /**
     * @param  string|null  $summary  The Warning's summary key; null keeps the list of failed checks.
     * @param  list<array{key: string, params: array<string, string>}>  $sentences  The check page's explanation, in order.
     */
    public function __construct(public ?string $summary, public array $sentences) {}

    /**
     * Null when no result is `fail` or the relay reported too little to explain it.
     *
     * @param  array{spf: string|null, dkim: string|null, dmarc: string|null, spf_domain?: string|null, dkim_domains?: list<array{domain: string, verdict: string}>|null, from_domain?: string|null, dmarc_policy?: string|null}|null  $mail
     */
    public static function of(?array $mail, PublicSuffixList $suffixes): ?self
    {
        if ($mail === null || ! in_array('fail', [$mail['spf'], $mail['dkim'], $mail['dmarc']], true)) {
            return null;
        }
        $signatures = $mail['dkim_domains'] ?? null;
        if ($signatures === null) {
            return new self(null, [self::sentence('relay_without_domains')]);
        }
        $from = $mail['from_domain'] ?? null;
        $spfDomain = $mail['spf_domain'] ?? null;
        $aligned = static fn (string $domain): bool => $from !== null && self::organization($domain, $suffixes) === self::organization($from, $suffixes);
        $dkim = static fn (string $verdict, bool $alignedOnly): string => implode(', ', array_column(array_filter($signatures,
            static fn (array $signature): bool => $signature['verdict'] === $verdict && $aligned($signature['domain']) === $alignedOnly), 'domain'));
        $spfPasses = $mail['spf'] === 'pass' && $spfDomain !== null;

        if ($mail['dmarc'] === 'fail' && $from !== null) {
            $spf = $spfPasses && ! $aligned($spfDomain) ? $spfDomain : null;
            $dkimElsewhere = $dkim('pass', false);
            [$summary, $reason] = match (true) {
                $spf !== null && $dkimElsewhere !== '' => ['dmarc_not_aligned', 'not_aligned'],
                $spf !== null => ['dmarc_not_aligned', 'not_aligned_spf'],
                $dkimElsewhere !== '' => ['dmarc_not_aligned', 'not_aligned_dkim'],
                default => ['dmarc_unauthenticated', 'unauthenticated'],
            };
            $policy = $mail['dmarc_policy'] ?? null;

            return new self('mail_delivery.'.$summary, [
                self::sentence($reason, array_filter(['spf_domain' => $spf, 'dkim_domain' => $dkimElsewhere, 'from_domain' => $from], static fn (?string $domain): bool => $domain !== null && $domain !== '')),
                self::sentence('action_domain_authentication', ['from_domain' => $from]),
                ...($policy === null ? [] : [self::sentence('policy_'.$policy)]),
            ]);
        }
        // DMARC still passed (or named no From domain): the failed method is the reason.
        $alignedDkim = $dkim('pass', true);
        if ($mail['spf'] === 'fail' && $spfDomain !== null) {
            return new self('mail_delivery.spf_failed', [
                self::sentence('spf_failed', ['spf_domain' => $spfDomain]),
                self::sentence('action_spf_record', ['spf_domain' => $spfDomain]),
                ...($mail['dmarc'] === 'pass' && $alignedDkim !== '' ? [self::sentence('dmarc_passes_dkim', ['dkim_domain' => $alignedDkim, 'from_domain' => (string) $from])] : []),
            ]);
        }
        $failedDkim = implode(', ', array_column(array_filter($signatures, static fn (array $signature): bool => $signature['verdict'] === 'fail'), 'domain'));
        if ($mail['dkim'] === 'fail' && $failedDkim !== '') {
            return new self('mail_delivery.dkim_failed', [
                self::sentence('dkim_failed', ['dkim_domain' => $failedDkim]),
                self::sentence('action_dkim_check', ['dkim_domain' => $failedDkim]),
                ...($mail['dmarc'] === 'pass' && $spfPasses && $aligned($spfDomain) ? [self::sentence('dmarc_passes_spf', ['spf_domain' => $spfDomain, 'from_domain' => (string) $from])] : []),
            ]);
        }

        return null;
    }

    /** The registrable domain; a name the list cannot resolve (an invalid A-label) is its own organization. */
    private static function organization(string $domain, PublicSuffixList $suffixes): string
    {
        try {
            $registrable = $suffixes->resolve(Domain::fromIDNA2008($domain))->registrableDomain()->toString();
        } catch (CannotProcessHost) {
            return $domain;
        }

        return $registrable === '' ? $domain : $registrable;
    }

    /**
     * @param  array<string, string>  $params
     * @return array{key: string, params: array<string, string>}
     */
    private static function sentence(string $key, array $params = []): array
    {
        return ['key' => 'mail_delivery.explain.'.$key, 'params' => $params];
    }
}
