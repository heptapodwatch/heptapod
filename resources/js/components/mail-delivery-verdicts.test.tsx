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
