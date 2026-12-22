import { useToasts } from '@/composables/useToasts';
import { sendChange, type ChangeMethod } from '@/lib/changes';
import { usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onScopeDispose, reactive, ref, type Ref } from 'vue';

export interface Draft<T extends object> {
    draft: T;
    isSending: Ref<boolean>;
    /** What is wrong with each field, after the server refused it. */
    errors: Ref<Record<string, string>>;
    /** What stopped it otherwise, for a dialog to show. Everywhere else it's said in the corner. */
    problem: Ref<string | null>;
    clearErrors: () => void;
    /**
     * Sends it, and resolves to whether it was accepted. Reset the draft then; otherwise it is still there. A dialog
     * passes whether it's still open, since it covers the corner where problems are said.
     */
    send: (method: ChangeMethod, url: string, data: Record<string, unknown>, isDialogOpen?: () => boolean) => Promise<boolean>;
    reset: () => void;
}

interface StoredDraft extends Draft<object> {
    /** How many boxes on the page are for this draft. */
    boxes: number;
    isEmpty: () => boolean;
}

const drafts = new Map<string, StoredDraft>();

function createDraft(empty: () => object): StoredDraft {
    const draft = reactive(empty());
    const isSending = ref(false);
    const errors = ref<Record<string, string>>({});
    const problem = ref<string | null>(null);
    const { showToast } = useToasts();

    function clearErrors(): void {
        errors.value = {};
        problem.value = null;
    }

    return {
        draft,
        isSending,
        errors,
        problem,
        clearErrors,
        boxes: 0,
        isEmpty: () => JSON.stringify(draft) === JSON.stringify(empty()),
        async send(method, url, data, isDialogOpen) {
            if (isSending.value) {
                return false;
            }

            isSending.value = true;
            clearErrors();

            const outcome = await sendChange(method, url, data, (message) => {
                if (isDialogOpen?.()) {
                    problem.value = message;
                } else {
                    showToast('error', message);
                }
            });

            errors.value = outcome.errors;
            isSending.value = false;

            if (isDialogOpen && !isDialogOpen()) {
                Object.values(outcome.errors).forEach((message) => showToast('error', message));
            }

            return outcome.accepted;
        },
        reset() {
            Object.assign(draft, empty());
            clearErrors();
        },
    };
}

/**
 * What the user has written and not sent yet, kept under a key that says where they wrote it.
 *
 * It outlives the box it is written in, which goes away more often than it seems: the app locks itself, new commits
 * move the line it is under, the diff changes layout, or the user looks something up on another page. Boxes with the
 * same key, such as those of one thread in the conversation and under its line in the diff, share it.
 *
 * It is only kept in memory. On disk, text written behind the app lock could be read without the PIN. Never use it for
 * tokens, keys or PINs.
 */
export function useDraft<T extends object>(key: string, empty: () => T): Draft<T> {
    const stored = drafts.get(key) ?? createDraft(empty);

    stored.boxes++;
    drafts.set(key, stored);

    onScopeDispose(() => {
        stored.boxes--;

        if (stored.boxes === 0 && !stored.isSending.value && stored.isEmpty()) {
            drafts.delete(key);
        }
    });

    return stored as unknown as Draft<T>;
}

/**
 * Whether the lock screen is showing. The user comes back to the page it takes the place of, so that one should look the
 * way they left it.
 */
export function isLocked(): boolean {
    return usePage().component === 'Lock';
}

/**
 * Keeps unsaved changes, such as those to a form, while the app is locked, and hands them back when the page is opened
 * again: straight after unlocking, or later when the user clicked a notification that took them elsewhere first. When
 * they leave the page themselves, the changes are gone like in any form.
 *
 * Returns what was kept, or null.
 */
export function useKeptWhileLocked<T>(key: string, unsaved: () => T | null): T | null {
    const { draft, reset } = useDraft(key, () => ({ unsaved: null as T | null }));
    const kept = draft.unsaved as T | null;

    reset();
    onBeforeUnmount(() => {
        if (isLocked()) {
            Object.assign(draft, { unsaved: unsaved() });
        }
    });

    return kept;
}
