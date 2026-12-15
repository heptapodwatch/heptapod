import { http } from '@inertiajs/core';
import { vi } from 'vitest';
import { serverClient } from '@/test/fake-server';

const urlOf = (url: string) => new URL(url, 'http://localhost');

type PickerEntities = {
    sites?: Heptapod.Data.Ui.PickerSiteData[];
    clients?: Heptapod.Data.Ui.ClientData[];
};

/**
 * Answers the server-searched pickers (`/pickers/{kind}`) from `entities` like PickerController: `ids` names those ids,
 * `q` matches the name. Every other request goes to `app` (a `stubServer` answer), or else to the HTTP client the test
 * installed before. Returns the picker answer, whose calls `pickerRequests` reads.
 */
export function stubPickerServer(
    entities: PickerEntities,
    app?: (url: string, init: RequestInit) => unknown,
) {
    const appClient = app ? serverClient(app) : http.getClient();
    const answer = vi.fn(async (url: string) => {
        const parsed = urlOf(url);
        const kind = parsed.pathname.match(
            /^\/pickers\/(sites|clients)$/,
        )?.[1] as keyof PickerEntities;
        const all: { id: number; name: string }[] = entities[kind] ?? [];
        const ids = (parsed.searchParams.get('ids') ?? '')
            .split(',')
            .filter(Boolean)
            .map(Number);
        const query = (parsed.searchParams.get('q') ?? '').toLocaleLowerCase();
        const options =
            ids.length > 0
                ? all.filter(({ id }) => ids.includes(id))
                : all.filter(({ name }) =>
                      name.toLocaleLowerCase().includes(query),
                  );
        return { ok: true, json: async () => ({ options, more: false }) };
    });
    const pickerClient = serverClient(answer);
    http.setClient({
        request: (config) =>
            /^\/pickers\/(sites|clients)$/.test(urlOf(config.url).pathname)
                ? pickerClient.request(config)
                : appClient.request(config),
    });
    return answer;
}

/** The picker requests the server received, as `kind?query` strings. */
export function pickerRequests(answer: {
    mock: { calls: unknown[][] };
}): string[] {
    return answer.mock.calls
        .map(([url]) => urlOf(url as string))
        .map(
            (url) =>
                `${url.pathname.slice('/pickers/'.length)}?${decodeURIComponent(url.search.slice(1))}`,
        );
}
