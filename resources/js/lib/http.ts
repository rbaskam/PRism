/** What the server answers with when the app has locked itself. */
export const LOCKED = 423;

/** What the server answers with when the page's token is from a session that has ended. */
export const SESSION_EXPIRED = 419;

/** What the server answers with when something was removed since the page was read. */
export const NOT_FOUND = 404;

/** A request the server refused, with a message the UI can show as is. */
export class HttpError extends Error {
    constructor(
        message: string,
        public readonly status: number,
        /** The reason in the server's own words, if it gave one. */
        public readonly reason: string | null = null,
        /** What is wrong with each field, when the server checked what was sent. */
        public readonly errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

function httpError(status: number, body: { message?: unknown; errors?: Record<string, string[]> } | null, failureLabel: string): HttpError {
    const reason = typeof body?.message === 'string' && body.message !== '' ? body.message : null;

    return new HttpError(reason === null ? `${failureLabel} (error ${status}).` : `${failureLabel}: ${reason}`, status, reason, body?.errors);
}

/** Read Laravel's XSRF-TOKEN cookie so plain fetch requests pass CSRF protection. */
export function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** GET a Laravel endpoint that answers with JSON (not an Inertia response). */
export async function getJson<T>(url: string, failureLabel = 'Request failed'): Promise<T> {
    const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });

    if (!response.ok) {
        throw httpError(response.status, await response.json().catch(() => null), failureLabel);
    }

    return (await response.json()) as T;
}

/**
 * POST JSON to a Laravel endpoint that answers with JSON (not an Inertia response).
 * Errors are thrown with a message the UI can show as is, prefixed with `failureLabel`.
 */
export function postJson<T>(url: string, data: Record<string, unknown> = {}, failureLabel = 'Request failed'): Promise<T> {
    return sendJson<T>('POST', url, data, failureLabel);
}

/** Like postJson, for PUT, PATCH and DELETE endpoints that answer with JSON. */
export async function sendJson<T>(
    method: 'POST' | 'PUT' | 'PATCH' | 'DELETE',
    url: string,
    data: Record<string, unknown> = {},
    failureLabel = 'Request failed',
): Promise<T> {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify(data),
    });

    const body = await response.json().catch(() => null);

    if (response.status === SESSION_EXPIRED) {
        throw new HttpError('Your session expired. Reload the page and try again.', response.status);
    }

    if (!response.ok) {
        throw httpError(response.status, body, failureLabel);
    }

    return body as T;
}
