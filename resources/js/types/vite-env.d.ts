/// <reference types="vite/client" />

declare module 'virtual:language-catalogs' {
    type Areas = Record<string, Record<string, string>>;
    const catalogs: Record<
        string,
        () => Promise<{ core: Areas; addons: Areas }>
    >;
    export default catalogs;
}

/** Loads a page-local translation area (scripts/page-catalogs.json) before the importing module evaluates. */
declare module 'virtual:page-catalog/*' {}
