import { cleanup, render } from '@testing-library/react';
import { I18nextProvider } from 'react-i18next';
import { afterEach, expect, it, vi } from 'vitest';
import { MailVerdicts } from './mail-delivery-verdicts';
import i18n from '@/lib/i18n';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { timezone: 'UTC' } }),
}));

afterEach(cleanup);

const mail = (
    spf: string | null,
    dkim: string | null,
    dmarc: string | null,
) => ({
    received_at: '2026-11-29T10:00:00+00:00',
    sent_at: null,
    from: null,
    message_id: null,
    delay_seconds: null,
    spf,
    dkim,
    dmarc,
    spf_domain: null,
    dkim_domains: null,
    from_domain: null,
    dmarc_policy: null,
});

it('shows pass as OK, fail as Warning, other protocol words as recorded and anything else as Not reported', async () => {
    await i18n.changeLanguage('en');

    // An unknown value never reaches the page as text, whatever the relay stored before validation existed.
    render(
        <I18nextProvider i18n={i18n}>
            <MailVerdicts mail={mail('pass', 'fail', '<b>forged</b>')} />
            <MailVerdicts mail={mail('softfail', null, 'none')} />
        </I18nextProvider>,
    );

    expect(document.body.textContent).not.toContain('forged');
    expect(
        [...document.querySelectorAll('[data-verdict]')].map((element) => [
            element.getAttribute('data-verdict'),
            element.querySelector('[data-state]')?.getAttribute('data-state'),
            element.textContent,
        ]),
    ).toEqual([
        ['pass', 'ok', 'SPF pass'],
        ['fail', 'warning', 'DKIM fail'],
        ['none', 'pending', 'DMARC Not reported'],
        ['softfail', 'pending', 'SPF softfail'],
        ['none', 'pending', 'DKIM Not reported'],
        ['none', 'pending', 'DMARC Not reported'],
    ]);
});

it('shows each result with the domain the receiving server checked, and no domain it did not report', async () => {
    await i18n.changeLanguage('en');

    render(
        <I18nextProvider i18n={i18n}>
            <MailVerdicts
                mail={{
                    ...mail('pass', 'pass', 'fail'),
                    spf_domain: 'bounce.provider.example',
                    dkim_domains: [
                        { domain: 'provider.example', verdict: 'pass' },
                        { domain: null, verdict: 'fail' },
                    ],
                    from_domain: 'client.example',
                    dmarc_policy: 'none',
                }}
            />
            <MailVerdicts
                mail={{
                    ...mail('fail', null, 'pass'),
                    spf_domain: null,
                    dkim_domains: [],
                    from_domain: 'client.example',
                    dmarc_policy: null,
                }}
            />
        </I18nextProvider>,
    );

    expect(
        [...document.querySelectorAll('[data-verdict]')].map(
            (element) => element.textContent,
        ),
    ).toEqual([
        'SPF pass · bounce.provider.example',
        'DKIM pass · provider.example',
        'DKIM fail',
        'DMARC fail · client.example · policy none',
        'SPF fail',
        'DKIM Not reported',
        'DMARC pass · client.example',
    ]);
});

it('shows the single aggregate DKIM chip when the signature list is cut or does not account for it', async () => {
    await i18n.changeLanguage('en');

    render(
        <I18nextProvider i18n={i18n}>
            <MailVerdicts
                mail={{
                    ...mail(null, 'pass', null),
                    dkim_domains: Array.from({ length: 10 }, (_, index) => ({
                        domain: `s${index}.client.example`,
                        verdict: 'fail',
                    })),
                }}
            />
            <MailVerdicts
                mail={{
                    ...mail(null, 'pass', null),
                    dkim_domains: [
                        { domain: 'client.example', verdict: 'fail' },
                    ],
                }}
            />
        </I18nextProvider>,
    );

    expect(
        [...document.querySelectorAll('[data-verdict]')]
            .map((element) => element.textContent)
            .filter((text) => text?.startsWith('DKIM')),
    ).toEqual(['DKIM pass', 'DKIM pass']);
});
