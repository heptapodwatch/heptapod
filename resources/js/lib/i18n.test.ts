import { expect, test } from 'vitest';
import i18n, { mergeCatalogs, registerPageCatalog, setLocale } from './i18n';
import { checkTypes } from './check-types';

test('addon catalogs translate check results without duplicate keys', async () => {
    await i18n.changeLanguage('en');
    expect(i18n.t('dns.succeeded')).toBe('DNS records are unchanged.');
    expect(checkTypes.uptime.label).toBe('checks.uptime.label');
    await i18n.changeLanguage('de');
    expect(i18n.t('dns.succeeded')).toBe('DNS-Einträge sind unverändert.');
    expect(i18n.t(checkTypes.uptime.label)).toBe('Erreichbarkeit');
    expect(() =>
        mergeCatalogs(
            { 'dns.succeeded': 'root' },
            { 'dns.succeeded': 'addon' },
        ),
    ).toThrow('Duplicate translation key: dns.succeeded');
});

test('Laravel placeholders, including uppercase variants, use i18next interpolation', async () => {
    await i18n.changeLanguage('en');
    expect(i18n.t('performance.succeeded', { average: '370' })).toBe(
        'Average response time is 370 ms.',
    );
    await i18n.changeLanguage('de');
    expect(
        i18n.t('The :attribute must be at least :length characters.', {
            attribute: 'passwort',
            length: 8,
        }),
    ).toContain('Passwort');
});

test('a page catalog loads for every loaded locale and cannot redefine a shared key', async () => {
    const key = 'test_page.title';
    await registerPageCatalog('test-page', {
        en: async () => ({ 'test_page.title': 'Title :name' }),
        de: async () => ({ 'test_page.title': 'Titel :name' }),
    });
    await i18n.changeLanguage('de');
    expect(i18n.t(key, { name: 'A' })).toBe('Titel A');
    await i18n.changeLanguage('en');
    expect(i18n.t(key, { name: 'A' })).toBe('Title A');
    await expect(
        registerPageCatalog('test-duplicate', {
            en: async () => ({ 'dns.succeeded': 'page' }),
            de: async () => ({ 'dns.succeeded': 'page' }),
        }),
    ).rejects.toThrow('Duplicate translation key: dns.succeeded');
});

test('the last locale switch wins and sets the html lang', async () => {
    await i18n.changeLanguage('en');
    document.documentElement.lang = 'en';
    setLocale('de');
    setLocale('en');
    // Drain the queued loads and language changes (one macrotask runs after every pending microtask).
    await new Promise((resolve) => setTimeout(resolve));
    expect(i18n.language).toBe('en');
    expect(document.documentElement.lang).toBe('en');
});
