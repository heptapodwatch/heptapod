import { languageCatalogs } from './scripts/language-catalogs';
import { fileURLToPath } from 'node:url';
import { configDefaults, defineConfig } from 'vitest/config';

export default defineConfig({
    plugins: [languageCatalogs()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        environment: 'jsdom',
        setupFiles: ['./resources/js/test/setup.ts'],
        fakeTimers: { now: Date.parse('2026-10-21T12:00:00Z') },
        retry: 0,
        sequence: { shuffle: true },
        // The example mail relay's parser decides which mail verdicts Heptapod trusts, so its test runs with the app's.
        include: [
            'resources/js/**/*.test.{ts,tsx}',
            'docs/examples/**/*.test.js',
        ],
        exclude: [...configDefaults.exclude, '**/.worktrees/**'],
    },
});
