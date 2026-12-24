// Opens the finished demo the way a visitor does and fails on anything the recording cannot answer.
// Every recorded page is requested; one page per type and language is rendered.
import { spawn } from 'node:child_process';
import { readdir, readFile } from 'node:fs/promises';
import { homedir, hostname, release } from 'node:os';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const demo = dirname(fileURLToPath(import.meta.url));
const port = 38911;
const base = `http://127.0.0.1:${port}`;
const server = spawn(
    'npx',
    ['wrangler', 'dev', '--port', String(port), '--ip', '127.0.0.1'],
    { cwd: demo, detached: true, stdio: 'ignore' },
);
const problems = [];

// A recording is public: nothing in it may name the machine that made it.
const traces = [hostname(), release(), homedir()].map(
    (name) => new RegExp(`(?<![\\w.-])${RegExp.escape(name)}(?![\\w-])`),
);
for (const locale of ['en', 'de'])
    for (const file of await readdir(`${demo}/dist/${locale}`, {
        recursive: true,
        withFileTypes: true,
    })) {
        if (!file.isFile()) continue;
        const path = `${file.parentPath}/${file.name}`;
        const text = await readFile(path, 'utf8');
        for (const trace of [...traces, /localhost/])
            if (trace.test(text)) problems.push(`${path}: contains ${trace}`);
    }
try {
    for (let attempt = 0; ; attempt++) {
        if (await fetch(base, { redirect: 'manual' }).catch(() => null)) break;
        if (attempt === 60) throw new Error('wrangler dev did not start');
        await new Promise((resolve) => setTimeout(resolve, 500));
    }
    const browser = await chromium.launch();
    const recorded = await Promise.all(
        ['en', 'de'].map(
            async (locale) =>
                new Set(
                    JSON.parse(
                        await readFile(
                            `${demo}/dist/${locale}/recording.json`,
                            'utf8',
                        ),
                    ).paths,
                ),
        ),
    );
    // Two parameters at once may differ: such an address falls back to the plain page by design.
    for (const path of recorded[0].symmetricDifference(recorded[1]))
        if (!path.includes('&'))
            problems.push(`${path}: recorded in one language only`);
    for (const locale of ['en', 'de']) {
        const { paths } = JSON.parse(
            await readFile(`${demo}/dist/${locale}/recording.json`, 'utf8'),
        );
        const cookie = `demo_locale=${locale}`;
        const context = await browser.newContext({
            viewport: { width: 1440, height: 1000 },
        });
        await context.addCookies([
            { name: 'demo_locale', value: locale, url: base },
        ]);
        const rendered = new Set();
        for (const path of paths) {
            const response = await fetch(base + path, {
                headers: { Cookie: cookie },
            });
            const html = await response.text();
            const page =
                /<script data-page="app" type="application\/json">([\s\S]*?)<\/script>/.exec(
                    html,
                )?.[1];
            if (!response.ok || !page) {
                // A recorded picture or JSON answer has no page.
                if (!response.ok)
                    problems.push(`${locale} ${response.status} ${path}`);
                continue;
            }
            if (
                /localhost|127\.0\.0\.1:(?!38911)|__(ORIGIN|HOST|PAGE|DEMO)__/.test(
                    html,
                )
            )
                problems.push(
                    `${locale} ${path}: a trace of the recording stack`,
                );
            const { component, props, flash } = JSON.parse(page);
            if (flash?.toast)
                problems.push(`${locale} ${path}: ${flash.toast.message}`);
            const kind = `${component} ${props.check?.key ?? ''}`;
            if (rendered.has(kind)) continue;
            rendered.add(kind);
            const tab = await context.newPage();
            tab.on('pageerror', (error) =>
                problems.push(`${locale} ${path}: ${error}`),
            );
            tab.on(
                'response',
                (sub) =>
                    sub.status() >= 400 &&
                    problems.push(
                        `${locale} ${path}: ${sub.status()} ${sub.url()}`,
                    ),
            );
            await tab.goto(base + path, { waitUntil: 'networkidle' });
            if (!(await tab.locator('main h1').count()))
                problems.push(`${locale} ${path}: no heading rendered`);
            await tab.close();
        }
        console.log(
            `${locale}: ${paths.length} addresses answered, ${rendered.size} kinds of page rendered`,
        );
        await context.close();
    }
    await browser.close();
} finally {
    if (server.pid) process.kill(-server.pid);
}
if (problems.length) {
    console.error(`Problems:\n${problems.join('\n')}`);
    process.exitCode = 1;
}
