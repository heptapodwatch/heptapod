import { readdirSync, readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const directory = 'public/build';
const manifest = JSON.parse(readFileSync(`${directory}/manifest.json`, 'utf8'));

const pageCatalogs = Object.values(
    JSON.parse(readFileSync('scripts/page-catalogs.json', 'utf8')),
);

// First-load JS includes static imports and the locale's page catalogs they load before the page renders, not every
// dynamically imported page or locale.
function collectFiles(key, locale, files = new Set()) {
    const chunk = manifest[key];
    if (files.has(chunk.file)) return files;
    files.add(chunk.file);
    for (const dependency of chunk.imports ?? [])
        collectFiles(dependency, locale, files);
    for (const dependency of chunk.dynamicImports ?? [])
        if (
            pageCatalogs.some(
                (file) => file.replace('{locale}', locale) === dependency,
            )
        )
            collectFiles(dependency, locale, files);
    return files;
}

// Rounded headroom over the measured EN/DE build; keep the shell free of charts and the other locale.
// 2026-11-29, charts load with their plots, DE raw KiB: sites/index 1501.0, sites/show 1726.3 (shell, settings as before).
const budgets = [
    ['shell', null, 1450],
    ['sites/index', 'resources/js/pages/sites/index.tsx', 1550],
    ['sites/show', 'resources/js/pages/sites/show.tsx', 1800],
    ['settings/profile', 'resources/js/pages/settings/profile.tsx', 1450],
];
const locales = readdirSync('lang', { withFileTypes: true })
    .filter((entry) => entry.isDirectory() && entry.name !== 'vendor')
    .map((entry) => entry.name)
    .sort();
for (const locale of locales) {
    for (const [name, page, budgetKiB] of budgets) {
        const files = collectFiles('resources/js/app.tsx', locale);
        const catalog = `resources/js/lib/catalogs/${locale}.ts`;
        collectFiles(catalog, locale, files);
        if (page) collectFiles(page, locale, files);
        let bytes = 0;
        let gzipBytes = 0;
        for (const file of files) {
            if (!file.endsWith('.js')) continue;
            const contents = readFileSync(`${directory}/${file}`);
            bytes += contents.length;
            gzipBytes += gzipSync(contents, { level: 9 }).length;
        }
        const passed = bytes <= budgetKiB * 1024;
        console.log(
            `${passed ? 'PASS' : 'FAIL'} ${locale} ${name}: ${(bytes / 1024).toFixed(1)} KiB raw / ${(gzipBytes / 1024).toFixed(1)} KiB gzip (raw budget ${budgetKiB} KiB)`,
        );
        if (!passed) process.exitCode = 1;
    }
}
