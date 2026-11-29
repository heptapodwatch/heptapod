// @vitest-environment node
import { describe, expect, test } from 'vitest';
import {
    firstField,
    parseAuthenticationResults,
    readHeaderBlock,
    verdicts,
} from './authentication-results.js';

const none = { spf: null, dkim: null, dmarc: null };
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
            results: [{ method: 'dmarc', verdict: 'pass' }],
        });
    });
});
