// Runs before the app. The recorded moment is "now", so "5 minutes ago" stays true however old the recording is.
(() => {
    const RealDate = Date;
    let started = RealDate.now();
    // Time passes for a minute, then stands still: later, every recorded check would look overdue.
    const now = () =>
        window.demo.now + Math.min(RealDate.now() - started, 60_000);
    window.Date = class extends RealDate {
        constructor(...values) {
            super(...(values.length ? values : [now()]));
        }
        static now() {
            return now();
        }
    };

    // Pages were recorded minutes apart, so each one brings its own now.
    document.addEventListener('inertia:beforeUpdate', ({ detail }) => {
        if (!detail.page.props.demoNow) return;
        window.demo.now = detail.page.props.demoNow;
        started = RealDate.now();
    });

    // Plausible, without cookies, only where the demo is public. It belongs to the website's statistics, so a visit counts
    // as its page /demo and the install link as /demo/install; which demo pages were opened is not recorded.
    const count = (path) =>
        window.plausible?.('pageview', {
            url: `https://heptapod.watch${path}`,
        });
    if (location.hostname === 'demo.heptapod.watch') {
        window.plausible = Object.assign(
            (...args) => window.plausible.q.push(args),
            { q: [], o: { autoCapturePageviews: false } },
        );
        const script = document.createElement('script');
        script.async = true;
        script.src = 'https://plausible.io/js/pa-fFvC2qctPHM48jqHz0Viu.js';
        document.head.append(script);
        count('/demo');
    }

    const text = {
        en: {
            label: 'Demo with invented data',
            short: 'Demo',
            install: 'Install Heptapod',
            hide: 'Hide',
        },
        de: {
            label: 'Demo mit erfundenen Daten',
            short: 'Demo',
            install: 'Heptapod installieren',
            hide: 'Ausblenden',
        },
    };
    const style = `
        :host { position: fixed; z-index: 40; bottom: 12px; left: 50%; transform: translateX(-50%); font: 500 13px/1 var(--font-sans, sans-serif); }
        div { display: flex; align-items: center; gap: 10px; padding: 6px 6px 6px 14px; border-radius: 999px; white-space: nowrap;
              background: var(--popover, #fff); color: var(--popover-foreground, #111); border: 1px solid var(--border, #ccc); box-shadow: 0 4px 16px rgb(0 0 0 / .16); }
        a { padding: 8px 12px; border-radius: 999px; background: var(--primary, #111); color: var(--primary-foreground, #fff); text-decoration: none; }
        button { all: unset; cursor: pointer; padding: 8px; border-radius: 999px; line-height: 1; }
        a:focus-visible, button:focus-visible { outline: 2px solid var(--ring, #555); outline-offset: 2px; }
        .short { display: none; }
        @media (width < 480px) { .long { display: none; } .short { display: inline; } }
        @media print { :host { display: none; } }`;

    document.addEventListener('DOMContentLoaded', () => {
        if (sessionStorage.getItem('demo-note') === 'hidden') return;
        const host = document.createElement('aside');
        const root = host.attachShadow({ mode: 'open' });
        const draw = () => {
            const { label, short, install, hide } =
                text[document.documentElement.lang] ?? text.en;
            host.setAttribute('aria-label', label);
            root.innerHTML = `<style>${style}</style><div><span class="long">${label}</span><span class="short">${short}</span><a href="https://heptapod.watch/docs/getting-started/install/">${install}</a><button type="button" aria-label="${hide}" title="${hide}">✕</button></div>`;
            root.querySelector('a').onclick = () => count('/demo/install');
            root.querySelector('button').onclick = () => {
                sessionStorage.setItem('demo-note', 'hidden');
                host.remove();
            };
        };
        draw();
        // The app changes the language without a page load.
        new MutationObserver(draw).observe(document.documentElement, {
            attributeFilter: ['lang'],
        });
        document.body.append(host);
    });
})();
