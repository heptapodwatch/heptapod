import { globSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { Plugin } from 'vite';

const registryId = 'virtual:language-catalogs';
const pageCatalogId = 'virtual:page-catalog/';
const catalogPath = 'resources/js/lib/catalogs';

// Keep one lazy, preloaded chunk per language without a hand-maintained module for each locale. Areas in
// page-catalogs.json leave that chunk: a page imports `virtual:page-catalog/<area>`, which loads the area per locale
// before the page module finishes evaluating (scripts/check-translations.php checks every use has that import).
export function languageCatalogs(): Plugin {
    let root: string;
    let pageCatalogs: Record<string, string>;
    return {
        name: 'heptapod-language-catalogs',
        configResolved(config) {
            root = config.root;
            pageCatalogs = JSON.parse(
                readFileSync(
                    resolve(root, 'scripts/page-catalogs.json'),
                    'utf8',
                ),
            );
        },
        resolveId(id) {
            if (id === registryId || id.startsWith(pageCatalogId))
                return `\0${id}`;
            if (id.startsWith(`/${catalogPath}/`))
                return resolve(root, `.${id}`);
        },
        load(id) {
            const locales = () =>
                [
                    ...new Set(
                        globSync('lang/*/*.json', { cwd: root }).map(
                            (file) => file.split('/')[1],
                        ),
                    ),
                ].sort();
            if (id === `\0${registryId}`) {
                return `export default {${locales()
                    .map(
                        (locale) =>
                            `${JSON.stringify(locale)}: () => import(${JSON.stringify(`/${catalogPath}/${locale}.ts`)})`,
                    )
                    .join(',')}};`;
            }
            if (id.startsWith(`\0${pageCatalogId}`)) {
                const area = id.slice(pageCatalogId.length + 1);
                const file = pageCatalogs[area];
                if (!file)
                    throw new Error(
                        `Unknown page catalog ${area}; list it in scripts/page-catalogs.json.`,
                    );
                return `import { registerPageCatalog } from '/resources/js/lib/i18n.ts';
                    await registerPageCatalog(${JSON.stringify(area)}, {${locales()
                        .map(
                            (locale) =>
                                `${JSON.stringify(locale)}: () => import(${JSON.stringify(`/${file.replace('{locale}', locale)}`)}).then((module) => module.default)`,
                        )
                        .join(',')}});`;
            }
            if (id.startsWith(resolve(root, catalogPath) + '/')) {
                const locale = id.slice(id.lastIndexOf('/') + 1, -3);
                const pageFiles = Object.values(pageCatalogs).map(
                    (file) => `'!/${file.replace('{locale}', locale)}'`,
                );
                // Mail text only renders on the server (scripts/check-translations.php keeps the browser off it).
                return `export const core = import.meta.glob(['/lang/${locale}/*.json', '!/lang/${locale}/mail.json', ${pageFiles.join(', ')}], { eager: true, import: 'default' });
                    export const addons = import.meta.glob(['/addons/*/lang/${locale}.json', ${pageFiles.join(', ')}], { eager: true, import: 'default' });`;
            }
        },
    };
}
