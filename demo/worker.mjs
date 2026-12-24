// Serves a recording (record.mjs) as if the app answered: pages and JSON reads from files, every write refused.
// Files under their own path (the build, icons) come from the assets layer and never reach this worker.
import { assetPath, normalize } from './urls.mjs';

const day = 86_400_000;
const locales = ['en', 'de'];
const text = {
    en: {
        write: 'This is a demo, so nothing is saved.',
        variant: 'The demo does not include this combination.',
        missing: 'The demo does not include this.',
    },
    de: {
        write: 'Dies ist eine Demo. Es wird nichts gespeichert.',
        variant: 'Diese Kombination ist in der Demo nicht enthalten.',
        missing: 'Das ist in der Demo nicht enthalten.',
    },
};

export default {
    async fetch(request, env) {
        const url = new URL(request.url);
        // A path like //example.org would be read as another host below.
        if (url.pathname.startsWith('//'))
            return Response.redirect(new URL('/status', url.origin), 302);
        const cookie = /(?:^|;\s*)demo_locale=(\w+)/.exec(
            request.headers.get('Cookie') ?? '',
        )?.[1];
        const locale = locales.includes(cookie) ? cookie : 'en';
        const demo = await recording(env, url, locale);
        const inertia = request.headers.has('X-Inertia');

        if (!['GET', 'HEAD'].includes(request.method)) {
            const body = await request.json().catch(() => ({}));
            // The app's own language switch works: the other language is a recording of its own.
            if (
                url.pathname === '/settings/profile' &&
                locales.includes(body.locale) &&
                body.locale !== locale
            )
                return new Response(null, {
                    status: 303,
                    headers: {
                        Location: back(request, url),
                        'Set-Cookie': `demo_locale=${body.locale}; Path=/; Max-Age=31536000; SameSite=Lax`,
                    },
                });
            const message = text[locale].write;
            if (!inertia)
                return json({ message, errors: { _refusal: [message] } }, 422);
            const from = await demo.page(new URL(back(request, url), url));
            return demo.render(
                from.page ?? (await demo.page(new URL('/status', url))).page,
                { inertia, message, refused: true },
            );
        }

        if (url.pathname === '/')
            return Response.redirect(new URL('/status', url), 302);

        const found = await demo.page(url);
        if (found.redirect)
            return Response.redirect(new URL(found.redirect, url), 302);
        if (found.page) {
            if (
                inertia &&
                request.headers.get('X-Inertia-Version') !== found.page.version
            )
                return new Response(null, {
                    status: 409,
                    headers: { 'X-Inertia-Location': url.href },
                });
            return demo.render(found.page, {
                inertia,
                message: found.exact ? null : text[locale].variant,
            });
        }
        const data = await demo.data(url);
        if (data !== null) return json(data);

        const message = text[locale].missing;
        if (inertia)
            return demo.render(
                (await demo.page(new URL(back(request, url), url))).page ??
                    (await demo.page(new URL('/status', url))).page,
                { inertia, message },
            );
        if (request.headers.get('Sec-Fetch-Mode') === 'navigate')
            return Response.redirect(new URL('/status', url), 302);
        return json({ message }, 404);
    },
};

const json = (body, status = 200) =>
    new Response(typeof body === 'string' ? body : JSON.stringify(body), {
        status,
        headers: {
            'Content-Type': 'application/json',
            'Cache-Control': 'no-store',
            'X-Robots-Tag': 'noindex',
        },
    });

/** Path and query of the page the visitor is on. */
function back(request, url) {
    const referer = request.headers.get('Referer');
    const from = referer ? new URL(referer) : null;
    return from?.origin === url.origin && !from.pathname.startsWith('//')
        ? from.pathname + from.search
        : '/status';
}

/** The addresses that may answer a request: itself, then itself with one of its parameters, then the plain page. */
function* candidates(url) {
    yield normalize(url);
    const parameters = [...url.searchParams];
    if (parameters.length > 1)
        for (const [name, value] of parameters) {
            const one = new URL(url.pathname, url);
            one.searchParams.set(name, value);
            yield normalize(one);
        }
    if (parameters.length) yield normalize(new URL(url.pathname, url));
}

async function recording(env, url, locale) {
    const read = async (path) => {
        const response = await env.ASSETS.fetch(
            new URL(`/${locale}/${path}`, url),
        );
        return response.ok ? response.text() : null;
    };
    const { recordedAt } = JSON.parse(await read('recording.json'));
    // Whole days only, so the time of day in every record stays what the charts and sentences say it is.
    const days = Math.floor((Date.now() - recordedAt) / day);
    const shifted = new Map();
    const current = (body) =>
        body
            .replaceAll('__ORIGIN__', url.origin)
            .replaceAll('__HOST__', url.host)
            .replace(/\b20\d\d-\d\d-\d\d(?=[T "\\])/g, (date) => {
                if (!shifted.has(date))
                    shifted.set(
                        date,
                        new Date(Date.parse(date) + days * day)
                            .toISOString()
                            .slice(0, 10),
                    );
                return shifted.get(date);
            });

    return {
        async page(target) {
            let exact = true;
            for (const key of candidates(target)) {
                const page = await read(assetPath(key, 'pages'));
                if (page !== null)
                    return { page: JSON.parse(current(page)), exact };
                const redirect = await read(assetPath(key, 'redirects'));
                if (redirect !== null) return { redirect };
                exact = false;
            }
            return {};
        },
        async data(target) {
            for (const key of candidates(target)) {
                const data = await read(assetPath(key, 'data'));
                if (data !== null) return current(data);
            }
            return null;
        },
        async render(page, { inertia, message, refused = false }) {
            page.props.demoNow += days * day;
            if (message)
                page.flash = {
                    ...page.flash,
                    toast: { type: 'info', message },
                };
            // The app treats `_refusal` as a refused write, so an open form stays open with what was typed.
            if (refused) page.props.errors = { _refusal: message };
            const headers = {
                Vary: 'X-Inertia, Cookie',
                'Cache-Control': 'no-store',
                'X-Robots-Tag': 'noindex',
            };
            if (inertia)
                return new Response(JSON.stringify(page), {
                    headers: {
                        ...headers,
                        'Content-Type': 'application/json',
                        'X-Inertia': 'true',
                    },
                });
            const shell = current(
                await read(
                    `shells/${page.component.replaceAll('/', '.')}.html`,
                ),
            );
            const setup = `<script>window.demo=${JSON.stringify({ now: page.props.demoNow })}</script><script src="/demo-client.js"></script>`;
            // Replacement functions, because page data may contain "$&".
            const html = shell
                .replace('__DEMO__', () => setup)
                .replace('__PAGE__', () =>
                    JSON.stringify(page).replaceAll('/', '\\/'),
                );
            return new Response(html, {
                headers: {
                    ...headers,
                    'Content-Type': 'text/html; charset=utf-8',
                },
            });
        },
    };
}
