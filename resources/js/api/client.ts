import type { components, paths } from './schema';

export type Activity = components['schemas']['Activity'];
export type ComputerDetails = components['schemas']['ComputerDetails'];
export type Alerts = components['schemas']['Alerts'];
export type Person = components['schemas']['Person'];
export type Computer = components['schemas']['Computer'];
export type Change = components['schemas']['Change'];
export type People = components['schemas']['People'];
export type Connection = components['schemas']['Connection'];

/** The API answered with an error, or nobody is signed in any more (401 or 419). */
export class ApiError extends Error {
    constructor(readonly status: number) {
        super(`The server answered with ${status}.`);
    }

    get signedOut(): boolean {
        return this.status === 401 || this.status === 419;
    }
}

type Method = 'get' | 'post' | 'put' | 'patch' | 'delete';

/** The body of an operation's 200 answer, as docs/openapi.yaml describes it. Undefined for 204. */
type Answer<P extends keyof paths, M extends Method> = paths[P][M] extends {
    responses: { 200: { content: { 'application/json': infer Body } } };
} ? Body : undefined;

/** What an operation needs besides its path: the ids in the path, what comes after the "?", and the body. */
type Input<P extends keyof paths, M extends Method> =
    & (paths[P][M] extends { parameters: { path: infer Ids } } ? { path: Ids } : unknown)
    & (paths[P][M] extends { parameters: { query?: infer Query } } ? { query?: Query } : unknown)
    & (paths[P][M] extends { requestBody: { content: { 'application/json': infer Body } } } ? { body: Body } : unknown);

function csrfToken(): string {
    const value = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='));

    return value ? decodeURIComponent(value.slice('XSRF-TOKEN='.length)) : '';
}

export async function api<P extends keyof paths, M extends Method>(
    method: M, path: P, input: Input<P, M> & { signal?: AbortSignal },
): Promise<Answer<P, M>> {
    const { path: ids = {}, query = {}, body, signal } = input as {
        path?: Record<string, string>; query?: Record<string, string | number | number[]>; body?: unknown; signal?: AbortSignal;
    };
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (method !== 'get') {
        headers['X-XSRF-TOKEN'] = csrfToken();
    }
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    const address = path.replace(/\{(\w+)\}/g, (_, name: string) => encodeURIComponent(ids[name] ?? ''));
    const search = new URLSearchParams(Object.entries(query).map(([name, value]) => [name, String(value)])).toString();
    const response = await fetch(`/api/v1${address}${search && `?${search}`}`, {
        method: method.toUpperCase(), headers, credentials: 'same-origin', signal, body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (!response.ok) {
        throw new ApiError(response.status);
    }

    return (response.status === 204 ? undefined : await response.json()) as Answer<P, M>;
}
