import { beforeEach, expect, test, vi } from 'vitest';

// Each test gets a fresh i18n module (its loads and page catalog registry) with English and German loaded.
beforeEach(() => {
    vi.resetModules();
    document.documentElement.lang = 'en';
});

async function freshI18n() {
    const module = await import('./i18n');
    await module.i18nReady;
    await module.loadLocale('de');
    return module;
}

// Drains queued loads and language changes: one macrotask runs after every pending microtask.
const settle = () => new Promise((resolve) => setTimeout(resolve));

test('addon catalogs translate check results without duplicate keys', async () => {
    const { default: i18n, mergeCatalogs } = await freshI18n();
    const { checkTypes } = await import('./check-types');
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
    const { default: i18n } = await freshI18n();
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

test('a page catalog loads for every loaded locale', async () => {
    const { default: i18n, registerPageCatalog } = await freshI18n();
    const key = 'test_page.title';
    await registerPageCatalog('test-page', {
        en: async () => ({ 'test_page.title': 'Title :name' }),
        de: async () => ({ 'test_page.title': 'Titel :name' }),
    });
    await i18n.changeLanguage('de');
    expect(i18n.t(key, { name: 'A' })).toBe('Titel A');
    await i18n.changeLanguage('en');
    expect(i18n.t(key, { name: 'A' })).toBe('Title A');
});

test('a page catalog that redefines a shared key is rejected and not loaded again', async () => {
    const { loadLocale, registerPageCatalog } = await freshI18n();
    const duplicate = vi.fn(async () => ({ 'dns.succeeded': 'page' }));
    await expect(
        registerPageCatalog('test-duplicate', { en: duplicate, de: duplicate }),
    ).rejects.toThrow('Duplicate translation key: dns.succeeded');
    duplicate.mockClear();
    await expect(loadLocale('de')).resolves.toBeUndefined();
    expect(duplicate).not.toHaveBeenCalled();
});

test('the last locale switch wins and sets the html lang', async () => {
    const { default: i18n, setLocale } = await freshI18n();
    await i18n.changeLanguage('en');
    setLocale('de');
    setLocale('en');
    await settle();
    expect(i18n.language).toBe('en');
    expect(document.documentElement.lang).toBe('en');
});

test('a locale switch whose catalog fails keeps the page language and reports the error', async () => {
    const { default: i18n, setLocale } = await freshI18n();
    await i18n.changeLanguage('en');
    const consoleError = vi
        .spyOn(console, 'error')
        .mockImplementation(() => undefined);
    setLocale('xx');
    await settle();
    expect(consoleError).toHaveBeenCalledWith(
        new Error('Missing translation catalog for xx'),
    );
    expect(i18n.language).toBe('en');
    expect(document.documentElement.lang).toBe('en');
    consoleError.mockRestore();
});
