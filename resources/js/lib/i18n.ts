import { router } from '@inertiajs/react';
import type { GlobalEvent } from '@inertiajs/core';
import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';
import { toast } from 'sonner';
import catalogModules from 'virtual:language-catalogs';

type CatalogModule = Awaited<ReturnType<(typeof catalogModules)[string]>>;

/** Adds the addon's keys to `root` in place; copying the growing catalog once per area cost a quadratic startup. */
export function mergeCatalogs(
    root: Record<string, string>,
    addon: Record<string, string>,
): void {
    for (const key of Object.keys(addon)) {
        if (Object.hasOwn(root, key)) {
            throw new Error(`Duplicate translation key: ${key}`);
        }
    }
    Object.assign(root, addon);
}

/** Laravel `:name` placeholders as i18next interpolations, keeping Laravel's case variants. */
function laravelPlaceholders(
    entries: Record<string, string>,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(entries).map(([key, value]) => [
            key,
            value.replace(
                /:([A-Za-z][A-Za-z0-9_]*)/g,
                (_, placeholder: string) => {
                    const name = placeholder.toLowerCase();
                    const format =
                        placeholder === placeholder.toUpperCase()
                            ? ', uppercase'
                            : placeholder[0] === placeholder[0]?.toUpperCase()
                              ? ', capitalize'
                              : '';
                    return `{{${name}${format}}}`;
                },
            ),
        ]),
    );
}

function catalog({ core, addons }: CatalogModule): Record<string, string> {
    const entries: Record<string, string> = {};
    for (const [, area] of Object.entries(core).sort(([a], [b]) =>
        a.localeCompare(b),
    )) {
        mergeCatalogs(entries, area);
    }
    for (const [, addon] of Object.entries(addons).sort(([a], [b]) =>
        a.localeCompare(b),
    )) {
        mergeCatalogs(entries, addon);
    }
    return entries;
}

type PageCatalogLoaders = Record<string, () => Promise<Record<string, string>>>;
/** Raw keys per loaded locale, so a page catalog cannot redefine a shared key. */
const loadedEntries = new Map<string, Record<string, string>>();
/** One load per locale and one per locale and page catalog (`de/settings`); a failed load may run again. */
const sharedLoads = new Map<string, Promise<void>>();
const pageLoads = new Map<string, Promise<void>>();
const pageCatalogs = new Map<string, PageCatalogLoaders>();

function loadOnce(
    loads: Map<string, Promise<void>>,
    key: string,
    load: () => Promise<void>,
): Promise<void> {
    let loading = loads.get(key);
    if (!loading) {
        loading = load();
        loads.set(key, loading);
        loading.catch(() => loads.delete(key));
    }
    return loading;
}

/** Adds a locale's shared catalog once; the app shell preloads the page locale's (resources/views/app.blade.php). */
function loadSharedCatalog(locale: string): Promise<void> {
    return loadOnce(sharedLoads, locale, async () => {
        const load = Object.hasOwn(catalogModules, locale)
            ? catalogModules[locale]
            : undefined;
        if (!load) throw new Error(`Missing translation catalog for ${locale}`);
        const entries = catalog(await load());
        loadedEntries.set(locale, entries);
        i18n.addResourceBundle(
            locale,
            'translation',
            laravelPlaceholders(entries),
        );
    });
}

function loadPageCatalog(locale: string, area: string): Promise<void> {
    return loadOnce(pageLoads, `${locale}/${area}`, async () => {
        const load = pageCatalogs.get(area)?.[locale];
        if (!load)
            throw new Error(
                `Missing ${area} translation catalog for ${locale}`,
            );
        const [entries] = await Promise.all([
            load(),
            loadSharedCatalog(locale),
        ]);
        mergeCatalogs(loadedEntries.get(locale)!, entries);
        i18n.addResources(locale, 'translation', laravelPlaceholders(entries));
    });
}

/** Loads a locale's shared catalog and every page catalog registered so far. */
export async function loadLocale(locale: string): Promise<void> {
    await Promise.all([
        loadSharedCatalog(locale),
        ...[...pageCatalogs.keys()].map((area) =>
            loadPageCatalog(locale, area),
        ),
    ]);
}

/**
 * Called by `virtual:page-catalog/<area>` (scripts/language-catalogs.ts): loads the area for every locale loaded or
 * loading, so its keys exist before the importing page renders and on a later locale switch (loadLocale). A catalog that
 * fails to load leaves the registry: its page module failed with it, and later locale switches must not retry it.
 */
export async function registerPageCatalog(
    area: string,
    loaders: PageCatalogLoaders,
): Promise<void> {
    pageCatalogs.set(area, loaders);
    try {
        await Promise.all(
            [...sharedLoads.keys()].map((locale) =>
                loadPageCatalog(locale, area),
            ),
        );
    } catch (error) {
        pageCatalogs.delete(area);
        throw error;
    }
}

const initialLocale =
    (typeof document !== 'undefined' && document.documentElement.lang) || 'en';

void i18n.use(initReactI18next).init({
    resources: {},
    lng: initialLocale,
    fallbackLng: 'en',
    keySeparator: false,
    nsSeparator: false,
    interpolation: { escapeValue: false },
});

/** Resolves once the page locale's catalog is loaded; the app renders after it (resources/js/app.tsx). */
export const i18nReady = loadLocale(initialLocale);

const formatter = i18n.services.formatter;
if (!formatter)
    throw new Error('i18next formatter is required for Laravel placeholders.');
formatter.add('uppercase', (value: unknown, language) =>
    String(value).toLocaleUpperCase(language),
);
formatter.add(
    'capitalize',
    (value: unknown, language) =>
        String(value).charAt(0).toLocaleUpperCase(language) +
        String(value).slice(1),
);

/** The latest requested locale: a slower earlier switch must not win, and `<html lang>` follows only a loaded locale. */
let desiredLocale = initialLocale;

function synchronizeLocale(locale: string): void {
    desiredLocale = locale;
    loadLocale(locale)
        .then(async () => {
            if (desiredLocale !== locale) return;
            if (i18n.language !== locale) await i18n.changeLanguage(locale);
            if (desiredLocale === locale)
                document.documentElement.lang = locale;
        })
        // The page stays in the loaded language; the next navigation tries the locale again.
        .catch((error: unknown) => {
            console.error(error);
            toast.warning(i18n.t('errors.network'));
        });
}

function synchronizePageLocale(
    event: GlobalEvent<'navigate'> | GlobalEvent<'success'>,
): void {
    synchronizeLocale(event.detail.page.props.locale);
}

// Navigate includes history; success also includes applied replacement and partial responses.
const removeNavigateListener = router.on('navigate', synchronizePageLocale);
const removeSuccessListener = router.on('success', synchronizePageLocale);
import.meta.hot?.dispose(() => {
    removeNavigateListener();
    removeSuccessListener();
});

export function setLocale(locale: string): void {
    document.cookie = `locale=${locale};path=/;max-age=31536000;SameSite=Lax`;
    synchronizeLocale(locale);
}

export default i18n;
