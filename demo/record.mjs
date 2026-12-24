// Records a seeded development stack into a static copy of the app: every page the UI reaches, as the server answered it.
// Pages are discovered, never listed, so a new feature is in the demo as soon as something links to it or a button asks for it.
// Usage: node demo/record.mjs <origin> <locale>   (demo/build.sh seeds the stack and records every language)
import { cp, mkdir, rm, writeFile } from 'node:fs/promises';
import { availableParallelism } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { assetPath, normalize } from './urls.mjs';

const [origin, locale] = [new URL(process.argv[2]).origin, process.argv[3]];
if (!['localhost', '127.0.0.1'].includes(new URL(origin).hostname))
    throw new Error(
        'Only a local, seeded stack may be recorded: a recording is public.',
    );

const root = dirname(dirname(fileURLToPath(import.meta.url)));
const dist = join(root, 'demo/dist');
const out = join(dist, locale);
// Requests that change something, leave the app or stream a file.
const skipped =
    /^\/(logout|login|dev|dev-login|api|build|storage|broadcasting|cron|up|docs|live)(\/|$)|\/(export|attachment)([./]|$)|\.(csv|zip)$/;
const workers = Math.max(
    2,
    Math.min(8, Math.floor(availableParallelism() / 2)),
);
const maxButtons = 40;

// The first language starts a new recording; build.sh records the others into it.
await rm(locale === 'en' ? dist : out, { recursive: true, force: true });
await mkdir(out, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({
    viewport: { width: 1440, height: 1000 },
    reducedMotion: 'reduce',
    locale,
});
// The recorder presses every button, so nothing it does may reach the stack as a write.
let recording = false;
context.setDefaultNavigationTimeout(120_000);
await context.route('**', (route) =>
    recording && !['GET', 'HEAD'].includes(route.request().method())
        ? route.abort()
        : route.continue(),
);

const version = await signIn();
recording = true;

const seen = new Map();
const queue = [];
const saved = new Set();
const shells = new Set();
const problems = [];
const stats = { pages: 0, responses: 0, files: 0, bytes: 0 };
let recordedAt = 0;

async function signIn() {
    const page = await context.newPage();
    const initial = () =>
        page.evaluate(() =>
            JSON.parse(document.querySelector('script[data-page]').textContent),
        );
    const confirmPassword = async () => {
        await page.locator('input[type=password]').fill('password');
        await page.locator('input[type=password]').press('Enter');
    };
    await page.goto(`${origin}/login`);
    await page.locator('input[type=email]').fill('test@example.test');
    await confirmPassword();
    await page.waitForURL('**/status');
    // Security settings ask for the password again; confirmed once, the page itself can be recorded.
    await page.goto(`${origin}/settings/security`);
    if (page.url().includes('confirm-password')) {
        await confirmPassword();
        await page.waitForURL('**/settings/security');
    }
    const { user } = (await initial()).props.auth;
    await page.evaluate(
        async (body) => {
            const response = await fetch('/settings/profile', {
                method: 'PATCH',
                redirect: 'manual',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector(
                        'meta[name=csrf-token]',
                    ).content,
                },
                body: JSON.stringify(body),
            });
            if (response.type !== 'opaqueredirect' && !response.ok)
                throw new Error(`Language not set: ${await response.text()}`);
        },
        {
            name: user.name,
            email: user.email,
            timezone: user.timezone_override,
            locale,
        },
    );
    await page.goto(`${origin}/status`);
    const { version, props } = await initial();
    if (props.locale !== locale)
        throw new Error(`The stack answers in ${props.locale}, not ${locale}.`);
    await page.close();
    return version;
}

function enqueue(href, from = '/') {
    const url = new URL(href, origin + from);
    if (url.origin !== origin || skipped.test(url.pathname)) return;
    const key = normalize(url);
    // One filter, sort or page away from the plain page; a combination falls back to the plain page (worker.mjs).
    if (from.includes('?') && key.includes('?')) return;
    if (seen.has(key)) return;
    seen.set(key, from);
    queue.push(key);
}

async function write(file, body) {
    await mkdir(dirname(file), { recursive: true });
    await writeFile(file, body);
    stats.bytes += body.length;
}

/** No trace of the recording machine: the stack's own address becomes a placeholder. */
const publicText = (text) =>
    text
        .replaceAll(origin.replaceAll('/', '\\/'), '__ORIGIN__')
        .replaceAll(origin, '__ORIGIN__')
        .replaceAll(new URL(origin).host, '__HOST__')
        .replaceAll(new URL(origin).hostname, '__HOST__');

async function saveResponse(response) {
    const url = new URL(response.url());
    const key = normalize(url);
    if (saved.has(key) || skipped.test(url.pathname)) return;
    saved.add(key);
    const type = response.headers()['content-type'] ?? '';
    if (type.includes('json')) {
        await write(
            join(out, assetPath(key, 'data')),
            publicText(await response.text()),
        );
        stats.responses++;
    } else if (/^(image|font)\//.test(type)) {
        // The assets layer serves it under its own path, without the worker.
        await write(join(dist, url.pathname), await response.body());
        stats.files++;
    }
}

async function record(key) {
    const response = await context.request.get(origin + key, {
        headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version },
    });
    const landed = normalize(new URL(response.url()));
    if (landed !== key) {
        await write(join(out, assetPath(key, 'redirects')), landed);
        enqueue(landed);
        return;
    }
    if (!response.ok())
        problems.push(`${response.status()} ${key} (from ${seen.get(key)})`);
    if (!response.headers()['x-inertia']) {
        if (response.ok()) await saveResponse(response);
        return;
    }
    const page = await response.json();
    // The moment this page was true; client.js makes it the visitor's now.
    page.props.demoNow = recordedAt = Date.now();
    await write(
        join(out, assetPath(key, 'pages')),
        publicText(JSON.stringify(page)),
    );
    stats.pages++;

    const tab = await context.newPage();
    // Read again once the page is done: a tab drops the bodies of its answers when it moves on or closes.
    const answers = new Map();
    tab.on('pageerror', (error) => problems.push(`${key}: ${error}`));
    tab.on('request', (request) => {
        // A page the UI asks for (a range, a filter, a tab); links count too, so a hover's prefetch adds nothing new.
        if (request.method() === 'GET' && request.headers()['x-inertia'])
            enqueue(request.url(), key);
    });
    tab.on('response', (sub) => {
        const { origin: from, pathname } = new URL(sub.url());
        const page =
            sub.headers()['x-inertia'] || sub.request().isNavigationRequest();
        if (
            from === origin &&
            sub.request().method() === 'GET' &&
            sub.ok() &&
            !page &&
            !pathname.startsWith('/build/')
        )
            answers.set(sub.url(), sub.request().headers().accept ?? '*/*');
    });
    try {
        const document = await tab.goto(origin + key, { waitUntil: 'load' });
        if (!shells.has(page.component)) {
            shells.add(page.component);
            await write(
                join(
                    out,
                    'shells',
                    `${page.component.replaceAll('/', '.')}.html`,
                ),
                shell(await document.text()),
            );
        }
        await tab.waitForLoadState('networkidle');
        for (const href of await tab.$$eval('a[href]', (links) =>
            links.map((link) => link.href),
        ))
            enqueue(href, key);
        if (!key.includes('?')) await pressButtons(tab, key);
    } finally {
        await tab.close();
    }
    for (const [url, accept] of answers) {
        const { pathname } = new URL(url);
        if (saved.has(normalize(new URL(url))) || skipped.test(pathname))
            continue;
        const answer = await context.request.get(url, {
            headers: { Accept: accept },
        });
        if (answer.ok()) await saveResponse(answer);
        else problems.push(`${answer.status()} ${url} (from ${key})`);
    }
}

/** The first HTML response of a page type, with its page data left open and the parts that need a server removed. */
const shell = (html) =>
    publicText(html)
        .replace(
            /(<script data-page="app" type="application\/json">)[\s\S]*?(<\/script>)/,
            '$1__PAGE__$2',
        )
        .replace(
            /<meta name="(csrf-token|heptapod-reverb|heptapod-rendered-at)"[^>]*>/g,
            '',
        )
        .replace('<head>', '<head>__DEMO__');

/**
 * Ranges, tabs, sorts, filters and sheets are buttons, not links. Each is pressed once on the plain page, so whatever it
 * asks the server for is recorded as well. Writes are blocked above.
 */
async function pressButtons(tab, key) {
    // Playwright's networkidle is reached once per page load, so requests after a click are counted here.
    let open = 0;
    tab.on('request', () => open++);
    tab.on('requestfinished', () => open--);
    tab.on('requestfailed', () => open--);
    const settle = async () => {
        for (let quiet = 0; quiet < 3; quiet = open > 0 ? 0 : quiet + 1)
            await tab.waitForTimeout(40);
    };
    const restore = async () => {
        if (
            await tab
                .locator(
                    '[role=dialog], [role=alertdialog], [role=menu], [role=listbox]',
                )
                .count()
        )
            await tab.keyboard.press('Escape');
        const { pathname, search } = new URL(tab.url());
        const covered = await tab
            .locator('[role=dialog], [role=alertdialog]')
            .count();
        if (pathname + search !== key || covered)
            await tab.goto(origin + key, { waitUntil: 'networkidle' });
    };
    const press = async (target) => {
        if (
            !(await target.isVisible().catch(() => false)) ||
            !(await target.isEnabled().catch(() => false))
        )
            return false;
        return target.click({ timeout: 4000 }).then(
            () => true,
            () => false,
        );
    };
    const buttons = tab.locator(
        'main button:not([role=combobox]):not([aria-disabled=true]), main [role=tab]',
    );
    for (
        let index = 0;
        index < Math.min(await buttons.count(), maxButtons);
        index++
    ) {
        if (!(await press(buttons.nth(index)))) continue;
        await settle();
        await restore();
    }
    const selects = tab.locator('main [role=combobox]:not(form *):not(input)');
    for (let index = 0; index < (await selects.count()); index++) {
        for (let option = 0; option < 25; option++) {
            if (!(await press(selects.nth(index)))) break;
            // A searchable list asks the server for its options first.
            await settle();
            const choices = tab.locator('[role=option]');
            await choices
                .first()
                .waitFor({ timeout: 4000 })
                .catch(() => {});
            const choice = choices.nth(option);
            if (option >= (await choices.count())) {
                await restore();
                break;
            }
            // By key where possible: a select ignores a click that comes while it is still opening. A searchable list
            // keeps the focus in its search field, so its options only take clicks.
            if ((await choice.getAttribute('cmdk-item')) === null)
                await choice.press('Enter', { timeout: 4000 }).catch(() => {});
            else await press(choice);
            await settle();
            await restore();
        }
    }
}

/** The command palette answers every beginning of a word in a site's, client's or server's name. */
async function recordSearches() {
    const starts = new Set(['']);
    for (const path of ['/sites', '/clients', '/servers']) {
        const list = await context.request.get(origin + path, {
            headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version },
        });
        for (const [, name] of (await list.text()).matchAll(
            /"(?:name|friendly_name|label|url|hostname)":"([^"]{2,60})"/g,
        ))
            for (const word of name.toLowerCase().split(/[^\p{L}\d&-]+/u))
                for (let end = 1; end <= Math.min(word.length, 12); end++)
                    starts.add(word.slice(0, end));
    }
    const list = [...starts];
    await Promise.all(
        Array.from({ length: workers }, async () => {
            while (list.length)
                await saveResponse(
                    await context.request.get(
                        `${origin}/search?q=${encodeURIComponent(list.pop())}`,
                        { headers: { Accept: 'application/json' } },
                    ),
                );
        }),
    );
}

await recordSearches();
enqueue('/status');
let active = 0;
await new Promise((resolve, reject) => {
    const next = () => {
        if (!queue.length && !active) resolve();
        while (queue.length && active < workers) {
            active++;
            record(queue.shift()).then(() => {
                active--;
                next();
            }, reject);
        }
    };
    next();
});
await browser.close();

for (const entry of [
    'build',
    'favicon.ico',
    'favicon.svg',
    'apple-touch-icon.png',
])
    await cp(join(root, 'public', entry), join(dist, entry), {
        recursive: true,
    });
await cp(join(root, 'demo/client.js'), join(dist, 'demo-client.js'));
await write(
    join(out, 'recording.json'),
    JSON.stringify({ recordedAt, paths: [...seen.keys()] }),
);

console.log(JSON.stringify({ locale, ...stats, components: [...shells] }));
if (problems.length) {
    console.error(`Problems:\n${problems.join('\n')}`);
    process.exitCode = 1;
}
