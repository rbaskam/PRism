/** What the server answers with when the app has locked itself. */
export const LOCKED = 423;

/** A request the server refused, with a message the UI can show as is. */
export class HttpError extends Error {
    constructor(
        message: string,
        public readonly status: number,
    ) {
        super(message);
    }
}

function httpError(status: number, body: { message?: unknown } | null, failureLabel: string): HttpError {
    const message =
        typeof body?.message === 'string' && body.message !== '' ? `${failureLabel}: ${body.message}` : `${failureLabel} (error ${status}).`;

    return new HttpError(message, status);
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

    if (response.status === 419) {
        throw new HttpError('Your session expired. Reload the page and try again.', response.status);
    }

    if (!response.ok) {
        throw httpError(response.status, body, failureLabel);
    }

    return body as T;
}
