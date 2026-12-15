import { http, HttpCancelledError, HttpResponseError } from '@inertiajs/core';
import type { HttpClient } from '@inertiajs/core';

/** A server answer in the shape of a fetch `Response`: `status` (or `ok`) and a JSON body. */
type Answer = { ok?: boolean; status?: number; json?: () => Promise<unknown> };

/**
 * Answers the app's JSON requests (`useHttpRequest`, through Inertia's HTTP client) from `answer`, called like
 * `fetch(url, init)` with the method upper-cased and the JSON body as sent. The real `useHttp` runs on top; a request
 * the app cancels rejects even while `answer` is still pending. Returns `answer` so a test can read the requests.
 */
export function stubServer<
    A extends (url: string, init: RequestInit) => unknown,
>(answer: A): A {
    http.setClient(serverClient(answer));
    return answer;
}

/** The HTTP client `stubServer` installs, for helpers that route only some URLs to `answer`. */
export function serverClient(
    answer: (url: string, init: RequestInit) => unknown,
): HttpClient {
    return {
        request: async (config) => {
            const cancelled = new Promise<never>((_, reject) => {
                const cancel = () =>
                    reject(
                        new HttpCancelledError(
                            'Request was cancelled',
                            config.url,
                        ),
                    );
                if (config.signal?.aborted) cancel();
                config.signal?.addEventListener('abort', cancel);
            });
            const response = (await Promise.race([
                answer(config.url, {
                    method: config.method.toUpperCase(),
                    body: config.data as BodyInit | undefined,
                    headers: config.headers as HeadersInit | undefined,
                    signal: config.signal,
                }),
                cancelled,
            ])) as Answer;
            const status =
                response.status ?? (response.ok === false ? 500 : 200);
            const body = response.json ? await response.json() : undefined;
            const result = {
                status,
                data: body === undefined ? '' : JSON.stringify(body),
                headers: {},
            };
            if (status >= 400) {
                throw new HttpResponseError(
                    `Request failed with status ${status}`,
                    result,
                    config.url,
                );
            }
            return result;
        },
    };
}
