// @vitest-environment node
import { describe, expect, test } from 'vitest';
import {
    authentication,
    firstField,
    MAX_DKIM_DOMAINS,
    parseAuthenticationResults,
    readHeaderBlock,
} from './authentication-results.js';

const none = { spf: null, dkim: null, dmarc: null };
const verdicts = (block) => {
    const { spf, dkim, dmarc } = authentication(block);
    return { spf, dkim, dmarc };
};
const mail = (...headers) =>
    [
        ...headers,
        'From: app@client.example',
        'Date: Sun, 29 Nov 2026 10:59:18 +0100',
        '',
        'body; dkim=pass',
    ].join('\r\n');

describe('verdicts', () => {
    test('reads the results Cloudflare prepends', () => {
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass; dkim=pass; dmarc=pass',
                ),
            ),
        ).toEqual({
            spf: 'pass',
            dkim: 'pass',
            dmarc: 'pass',
        });
    });

    test('never falls through to a later field when the first one holds a line or paragraph separator', () => {
        expect(
            verdicts(
                mail(
                    'Authentication-Results: sender.example; dkim=pass reason="a\u2028b"',
                    'Authentication-Results: mx.cloudflare.net; spf=pass; dkim=pass; dmarc=pass',
                ),
            ),
        ).toEqual(none);
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass reason="a\u2029b"; dkim=pass; dmarc=pass',
                ),
            ).spf,
        ).toBe('pass');
    });

    test('ignores a sender header after Cloudflare’s, even when Cloudflare reported a method less', () => {
        const block = mail(
            'Authentication-Results: mx.cloudflare.net; spf=softfail; dmarc=fail',
            'Authentication-Results: mx.cloudflare.net; dkim=pass; dmarc=pass',
        );
        expect(verdicts(block)).toEqual({
            spf: 'softfail',
            dkim: null,
            dmarc: 'fail',
        });
    });

    test('trusts nothing when a sender header comes first', () => {
        const block = mail(
            'Authentication-Results: evil.example; spf=pass; dkim=pass; dmarc=pass',
            'Authentication-Results: mx.cloudflare.net; dkim=fail',
        );
        expect(verdicts(block)).toEqual(none);
    });

    test('unfolds a folded field and ignores comments', () => {
        const block = mail(
            'Authentication-Results: mx.cloudflare.net;',
            '\tspf=pass (mx.cloudflare.net: domain of a; b designates 192.0.2.1) smtp.mailfrom=a@client.example;',
            ' dkim=fail (bad signature) header.d=client.example;',
            '  dmarc=pass header.from=client.example',
        );
        expect(verdicts(block)).toEqual({
            spf: 'pass',
            dkim: 'fail',
            dmarc: 'pass',
        });
    });

    test('accepts a quoted and a versioned authserv-id, nothing near it', () => {
        expect(
            verdicts(
                mail(
                    'Authentication-Results: "mx.cloudflare.net" 1; dkim=pass',
                ),
            ),
        ).toEqual({ ...none, dkim: 'pass' });
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net 1; dkim/1=pass',
                ),
            ),
        ).toEqual({ ...none, dkim: 'pass' });
        expect(
            verdicts(
                mail(
                    'Authentication-Results: "mx.cloudflare.net, evil" ; dkim=pass',
                ),
            ),
        ).toEqual(none);
        expect(
            verdicts(
                mail(
                    'Authentication-Results: MX.cloudflare.net.evil.example; dkim=pass',
                ),
            ),
        ).toEqual(none);
        // A quoted authserv-id that hides a separator stays one value.
        expect(
            verdicts(
                mail(
                    'Authentication-Results: "evil; mx.cloudflare.net"; dkim=pass',
                ),
            ),
        ).toEqual(none);
    });

    test('reports no results, unknown words and malformed fields as not reported', () => {
        expect(
            verdicts(mail('Authentication-Results: mx.cloudflare.net; none')),
        ).toEqual(none);
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=bogus; dkim=PASS',
                ),
            ),
        ).toEqual({ ...none, dkim: 'pass' });
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net extra; dkim=pass',
                ),
            ),
        ).toEqual(none);
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net; dkim=pass (unclosed',
                ),
            ),
        ).toEqual(none);
        expect(verdicts(mail('Subject: no results'))).toEqual(none);
    });

    test('lets one passing DKIM signature win', () => {
        expect(
            verdicts(
                mail(
                    'Authentication-Results: mx.cloudflare.net; dkim=fail header.d=a; dkim=pass header.d=b',
                ),
            ),
        ).toEqual({
            ...none,
            dkim: 'pass',
        });
    });

    test('never reads past the header block', () => {
        expect(verdicts(mail('Subject: canary'))).toEqual(none);
    });
});

// The Authentication-Results Cloudflare wrote for a real canary sent through a mail provider; domains and IP replaced.
const providerSample = [
    'ARC-Authentication-Results: i=1; mx.cloudflare.net;',
    '\tdkim=pass header.d=1234567.k1.providersend.example header.s=provider1 header.b=<sig>;',
    '\tdmarc=fail (policy not aligned) header.from=marktladen.example policy.dmarc=none;',
    '\tspf=pass (mx.cloudflare.net: domain of postmaster@shared-p200-i2.d.sp2-provider.example designates 192.0.2.10 as permitted sender) smtp.helo=shared-p200-i2.d.sp2-provider.example;',
    '\tspf=pass (mx.cloudflare.net: domain of bounces-1-2@shared-p200-i2.d.sp2-provider.example designates 192.0.2.10 as permitted sender) smtp.mailfrom=bounces-1-2@shared-p200-i2.d.sp2-provider.example;',
    '\tarc=none smtp.remote-ip=192.0.2.10',
    'Authentication-Results: mx.cloudflare.net;',
    '\tdkim=pass header.d=1234567.k1.providersend.example header.s=provider1 header.b=<sig>;',
    '\tdmarc=fail (policy not aligned) header.from=marktladen.example policy.dmarc=none;',
    '\tspf=pass (mx.cloudflare.net: domain of postmaster@shared-p200-i2.d.sp2-provider.example designates 192.0.2.10 as permitted sender) smtp.helo=shared-p200-i2.d.sp2-provider.example;',
    '\tspf=pass (mx.cloudflare.net: domain of bounces-1-2@shared-p200-i2.d.sp2-provider.example designates 192.0.2.10 as permitted sender) smtp.mailfrom=bounces-1-2@shared-p200-i2.d.sp2-provider.example;',
    '\tarc=none smtp.remote-ip=192.0.2.10',
    'DKIM-Signature: v=1; a=rsa-sha256; c=relaxed/relaxed; d=1234567.k1.providersend.example;',
    ' q=dns/txt; s=provider1; bh=<sig>;',
    '        b=<sig>',
    'From: "Unser Marktladen" <admin@marktladen.example>',
    '',
    'body',
].join('\r\n');

describe('domains', () => {
    test('reads the domains of a real Cloudflare field, never an address', () => {
        const result = authentication(providerSample);
        expect(result).toEqual({
            spf: 'pass',
            dkim: 'pass',
            dmarc: 'fail',
            spf_domain: 'shared-p200-i2.d.sp2-provider.example',
            dkim_domains: [
                { domain: '1234567.k1.providersend.example', verdict: 'pass' },
            ],
            from_domain: 'marktladen.example',
            dmarc_policy: 'none',
        });
        expect(JSON.stringify(result)).not.toContain('@');
    });

    test('takes the SPF verdict of the smtp.mailfrom entry, not of smtp.helo', () => {
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass smtp.helo=mta.provider.example; spf=fail smtp.mailfrom=bounce@provider.example',
                ),
            ),
        ).toMatchObject({ spf: 'fail', spf_domain: 'provider.example' });
        // Without smtp.mailfrom the verdict follows the earlier rule and names no domain.
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=fail smtp.helo=a.example; spf=pass smtp.helo=b.example',
                ),
            ),
        ).toMatchObject({ spf: 'pass', spf_domain: null });
    });

    test('takes the domain after the whole mailbox, never a piece of its local part', () => {
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass smtp.mailfrom=dept.team=tag@bounce.example',
                ),
            ).spf_domain,
        ).toBe('bounce.example');
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass smtp.mailfrom=a/b.c@bounce.example header.x=y',
                ),
            ).spf_domain,
        ).toBe('bounce.example');
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass smtp.mailfrom="a@b.example"@bounce.example',
                ),
            ).spf_domain,
        ).toBe('bounce.example');
        // A local part may start with a separator; the entry still counts.
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass smtp.helo=mx.example; spf=fail smtp.mailfrom=/tag@bounce.example',
                ),
            ),
        ).toMatchObject({ spf: 'fail', spf_domain: 'bounce.example' });
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=fail smtp.mailfrom==tag@bounce.example',
                ),
            ).spf_domain,
        ).toBe('bounce.example');
    });

    test('lists every DKIM signature with its verdict, and none without one', () => {
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; dkim=fail header.d=client.example; dkim=pass header.d=provider.example; dkim=pass',
                ),
            ),
        ).toMatchObject({
            dkim: 'pass',
            dkim_domains: [
                { domain: 'client.example', verdict: 'fail' },
                { domain: 'provider.example', verdict: 'pass' },
                // A signature without its domain still counts: Heptapod must not read it as missing.
                { domain: null, verdict: 'pass' },
            ],
        });
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; spf=pass smtp.mailfrom=client.example; dmarc=pass header.from=client.example',
                ),
            ),
        ).toEqual({
            spf: 'pass',
            dkim: null,
            dmarc: 'pass',
            spf_domain: 'client.example',
            dkim_domains: [],
            from_domain: 'client.example',
            dmarc_policy: null,
        });
        const many = Array.from(
            { length: MAX_DKIM_DOMAINS + 2 },
            (_, index) => `dkim=pass header.d=s${index}.client.example`,
        ).join('; ');
        expect(
            authentication(
                mail(`Authentication-Results: mx.cloudflare.net; ${many}`),
            ).dkim_domains,
        ).toHaveLength(MAX_DKIM_DOMAINS);
    });

    test('reads quoted and commented values and reports what is not a domain as null', () => {
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; dmarc=fail header.from = (sender) "Client.Example." policy.dmarc=REJECT; dkim=pass header.d="a..b"; spf=pass smtp.mailfrom="<evil>"',
                ),
            ),
        ).toEqual({
            spf: 'pass',
            dkim: 'pass',
            dmarc: 'fail',
            spf_domain: null,
            dkim_domains: [{ domain: null, verdict: 'pass' }],
            from_domain: 'client.example',
            dmarc_policy: 'reject',
        });
        expect(
            authentication(
                mail(
                    'Authentication-Results: mx.cloudflare.net; dmarc=fail policy.dmarc=bogus',
                ),
            ),
        ).toMatchObject({ from_domain: null, dmarc_policy: null });
    });

    test('reports no domains from an untrusted field', () => {
        expect(
            authentication(
                mail(
                    'Authentication-Results: evil.example; dkim=pass header.d=client.example; dmarc=pass header.from=client.example',
                ),
            ),
        ).toEqual({
            ...none,
            spf_domain: null,
            dkim_domains: [],
            from_domain: null,
            dmarc_policy: null,
        });
    });
});

describe('header block', () => {
    test('takes the first physical field, not a later one or a continuation', () => {
        const block = mail(
            'X-Note: see',
            ' Date: Mon, 1 Jan 2001 00:00:00 +0000',
            'Date: Sun, 29 Nov 2026 10:59:18 +0100',
        );
        expect(firstField(block, 'date')).toBe(
            ' Sun, 29 Nov 2026 10:59:18 +0100',
        );
    });

    test('reads the stream only up to the empty line and the byte cap', async () => {
        const encoder = new TextEncoder();
        const stream = (chunks) =>
            new ReadableStream({
                pull(controller) {
                    const chunk = chunks.shift();
                    if (chunk === undefined) controller.close();
                    else controller.enqueue(encoder.encode(chunk));
                },
            });
        await expect(
            readHeaderBlock(
                stream([
                    'Authentication-Results: mx.cloudflare.net;',
                    ' dkim=pass\r\n\r\nbody',
                    ' more',
                ]),
            ),
        ).resolves.toBe('Authentication-Results: mx.cloudflare.net; dkim=pass');
        await expect(
            readHeaderBlock(
                stream(['Subject: ' + 'x'.repeat(100), 'never read']),
                20,
            ),
        ).resolves.toBe('Subject: xxxxxxxxxxx');
    });

    test('parses the shape RFC 8601 allows', () => {
        expect(
            parseAuthenticationResults(
                ' mx.cloudflare.net; dmarc=pass header.from=client.example',
            ),
        ).toEqual({
            authservId: 'mx.cloudflare.net',
            results: [
                {
                    method: 'dmarc',
                    verdict: 'pass',
                    properties: { 'header.from': 'client.example' },
                },
            ],
        });
    });
});
