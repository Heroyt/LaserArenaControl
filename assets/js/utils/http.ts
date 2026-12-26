/** A request to LAC's JSON endpoints. */

/** A response other than 2xx, with what LAC's `ErrorResponse` says about it. */
export class HttpError extends Error {
    constructor(
        readonly status: number,
        readonly title: string,
        readonly detail: string,
        readonly body: unknown,
    ) {
        super(title);
        this.name = 'HttpError';
    }
}

export type RequestOptions = {
    method?: 'GET' | 'POST' | 'DELETE';
    body?: Record<string, unknown>;
    signal?: AbortSignal;
    /** The request goes on when the page is left (a save made while leaving). */
    keepalive?: boolean;
};

/** The decoded JSON (or the text) of a 2xx response; rejects with `HttpError` otherwise. */
export async function request<T>(url: string, options: RequestOptions = {}): Promise<T> {
    const headers: Record<string, string> = { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' };
    if (options.body !== undefined) headers['Content-Type'] = 'application/json';
    const response = await fetch(url, {
        method: options.method ?? 'GET',
        headers,
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
        signal: options.signal,
        keepalive: options.keepalive,
    });
    const body: unknown = response.headers.get('Content-Type')?.includes('application/json') ? await response.json() : await response.text();
    if (response.ok) return body as T;
    throw new HttpError(response.status, text(body, 'title') ?? text(body, 'error') ?? response.statusText, text(body, 'detail') ?? '', body);
}

function text(body: unknown, key: string): string | undefined {
    if (typeof body !== 'object' || body === null) return undefined;
    const value = (body as Record<string, unknown>)[key];
    return typeof value === 'string' ? value : undefined;
}
