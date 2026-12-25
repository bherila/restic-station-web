import type { components, paths } from './schema';

export type Person = components['schemas']['Person'];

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

/** The body of an operation's 200 answer, as docs/openapi.yaml describes it. */
type Answer<P extends keyof paths, M extends Method> = paths[P][M] extends {
    responses: { 200: { content: { 'application/json': infer Body } } };
} ? Body : never;

function csrfToken(): string {
    const value = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='));

    return value ? decodeURIComponent(value.slice('XSRF-TOKEN='.length)) : '';
}

export async function api<P extends keyof paths, M extends Method>(method: M, path: P, signal?: AbortSignal): Promise<Answer<P, M>> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (method !== 'get') {
        headers['X-XSRF-TOKEN'] = csrfToken();
    }

    const response = await fetch(`/api/v1${path}`, { method: method.toUpperCase(), headers, credentials: 'same-origin', signal });
    if (!response.ok) {
        throw new ApiError(response.status);
    }

    return await response.json() as Answer<P, M>;
}
