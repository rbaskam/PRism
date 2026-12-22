import { pageVisit } from '@/components/pull-request/utils';
import { useToasts } from '@/composables/useToasts';
import { getJson, HttpError, LOCKED, NOT_FOUND, sendJson, SESSION_EXPIRED } from '@/lib/http';
import { router } from '@inertiajs/vue3';

export type ChangeMethod = Parameters<typeof sendJson>[0];

export interface ChangeOutcome {
    accepted: boolean;
    /** What is wrong with each field, to show beside it. */
    errors: Record<string, string>;
}

/** What the server answers with (see the AnswerWithOutcome middleware). Null when the answer isn't from PRism. */
type Outcome = { message: string | null } | null;

/** Reading anything brings a new token along, so a page that was open longer than its session can still send. */
async function sendWithFreshToken(method: ChangeMethod, url: string, data: Record<string, unknown>): Promise<Outcome> {
    try {
        return await sendJson<Outcome>(method, url, data);
    } catch (error) {
        if (!(error instanceof HttpError) || error.status !== SESSION_EXPIRED) {
            throw error;
        }

        await getJson(route('alerts.index'));

        return sendJson<Outcome>(method, url, data);
    }
}

function describeProblem(error: unknown): string {
    if (!(error instanceof HttpError) || error.status >= 500) {
        return 'PRism ran into a problem, so this may not have been sent. Check before you try again.';
    }

    return error.status === NOT_FOUND ? 'This is no longer in PRism, so nothing was sent.' : (error.reason ?? error.message);
}

function showProblem(message: string): void {
    useToasts().showToast('error', message);
}

/**
 * Sends a change, such as a comment, and says in the corner what came of it. A dialog covers the corner, so one says
 * itself what went wrong (`sayProblem`).
 *
 * It is a request of its own, not an Inertia visit: Inertia stops telling the page about a visit when the next one
 * starts or the page is left, so the page wouldn't know whether a comment was posted.
 *
 * The page is read again before this finishes. That shows the change, or what stopped it: the lock screen when the app
 * has locked itself, and the offer to restart PRism when its server has stopped.
 */
export async function sendChange(
    method: ChangeMethod,
    url: string,
    data: Record<string, unknown> = {},
    sayProblem: (message: string) => void = showProblem,
): Promise<ChangeOutcome> {
    const { showToast } = useToasts();
    const outcome: ChangeOutcome = { accepted: false, errors: {} };

    try {
        const answer = await sendWithFreshToken(method, url, data);

        if (answer === null) {
            throw new Error('Something other than PRism answered.');
        }

        outcome.accepted = true;

        if (answer.message) {
            showToast('success', answer.message);
        }
    } catch (error) {
        const fields = error instanceof HttpError ? Object.entries(error.errors) : [];

        outcome.errors = Object.fromEntries(fields.map(([field, messages]) => [field, messages[0]]));

        // The lock screen speaks for itself.
        if (fields.length === 0 && !(error instanceof HttpError && error.status === LOCKED)) {
            sayProblem(describeProblem(error));
        }
    }

    await new Promise<void>((resolve) => router.reload(pageVisit({ onFinish: () => resolve() })));

    return outcome;
}
