// One name per recorded URL, shared by the recorder and the worker so both always look in the same place.

/** Path plus sorted query, without a hash or trailing slash. */
export function normalize(url) {
    const query = [...url.searchParams]
        .filter(([, value]) => value !== '')
        .sort(([a, x], [b, y]) => (a + x < b + y ? -1 : 1))
        .map(
            ([name, value]) =>
                `${encodeURIComponent(name)}=${encodeURIComponent(value)}`,
        )
        .join('&');
    const path = url.pathname.replace(/(.)\/+$/, '$1');
    return query ? `${path}?${query}` : path;
}

/** File below dist/<kind>/; the query is part of the name, so it needs no escaping rules of its own. */
export function assetPath(key, kind) {
    const [path, query] = key.split('?');
    const name = path === '/' ? 'index' : path.slice(1);
    return `${kind}/${name}${query ? `@${query.replace(/[^\w=.-]/g, '_')}` : ''}.json`;
}
