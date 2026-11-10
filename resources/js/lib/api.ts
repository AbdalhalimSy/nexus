/**
 * Thin JSON client for the session-authenticated dashboard API.
 * Uses Laravel's XSRF-TOKEN cookie (refreshed on every response) as the CSRF header.
 */

export class ApiError extends Error {
    status: number;
    errors: Record<string, string[]>;

    constructor(status: number, message: string, errors: Record<string, string[]> = {}) {
        super(message);
        this.status = status;
        this.errors = errors;
    }

    field(name: string): string | undefined {
        return this.errors[name]?.[0];
    }
}

function xsrfToken(): string | null {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (match) return decodeURIComponent(match[1]);
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? null;
}

type Query = Record<string, string | number | boolean | null | undefined>;

export function buildQuery(query?: Query): string {
    if (!query) return '';
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(query)) {
        if (value === undefined || value === null || value === '' || value === false) continue;
        params.set(key, value === true ? '1' : String(value));
    }
    const s = params.toString();
    return s ? `?${s}` : '';
}

let onUnauthenticated: (() => void) | null = null;
export function setUnauthenticatedHandler(fn: () => void) {
    onUnauthenticated = fn;
}

async function request<T>(method: string, path: string, body?: unknown, query?: Query): Promise<T> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const token = xsrfToken();
    if (token) headers['X-XSRF-TOKEN'] = token;

    let payload: BodyInit | undefined;
    if (body instanceof FormData) {
        payload = body;
    } else if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
    }

    const res = await fetch(`/api/${path.replace(/^\//, '')}${buildQuery(query)}`, {
        method,
        headers,
        body: payload,
        credentials: 'same-origin',
    });

    const data = res.headers.get('content-type')?.includes('application/json') ? await res.json().catch(() => ({})) : {};

    if (!res.ok) {
        if (res.status === 401 && onUnauthenticated && !path.startsWith('auth/')) onUnauthenticated();
        const message =
            res.status === 419
                ? 'Your session expired. Reload the page and try again.'
                : res.status === 429
                  ? 'Too many requests. Slow down and try again shortly.'
                  : (data as { message?: string }).message || `Request failed (${res.status})`;
        throw new ApiError(res.status, message, (data as { errors?: Record<string, string[]> }).errors ?? {});
    }

    return data as T;
}

export const api = {
    get: <T>(path: string, query?: Query) => request<T>('GET', path, undefined, query),
    post: <T>(path: string, body?: unknown) => request<T>('POST', path, body ?? {}),
    put: <T>(path: string, body?: unknown) => request<T>('PUT', path, body ?? {}),
    del: <T>(path: string, body?: unknown) => request<T>('DELETE', path, body),
};

export function newIdempotencyKey(): string {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    return 'dash-' + Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}
