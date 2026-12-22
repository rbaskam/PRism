import { useDraft } from '@/composables/useDraft';
import { useToasts } from '@/composables/useToasts';
import { sendChange } from '@/lib/changes';
import type { PullRequestFile } from '@/types';
import { computed } from 'vue';
import type { QuestionTarget } from './code-questions';
import { refreshConversation } from './utils';

/** The boxes that open under selected lines: a question for Claude, or a comment for GitHub. */
export type LineBox = 'ask' | 'comment';

/** The button a text was sent with: "Ask Claude", "Comment now" or "Add to review". */
export type LineAction = 'ask' | 'comment' | 'review';

/** Rows of a file's diff: the one chosen first and the one the selection was extended to. */
export interface LineSelection {
    path: string;
    anchor: number;
    focus: number;
}

interface SelectedLines {
    selection: LineSelection | null;
    /** The diff the rows were chosen in. In a newer one, the same rows are other lines. */
    patch: string | null;
}

/** A comment or question on its way to the server, with the lines it was written on. */
interface SentText extends SelectedLines {
    id: number;
    action: LineAction;
    box: LineBox;
    text: string;
}

interface LineDraft extends SelectedLines {
    /** The box that is open under the selected lines. */
    box: LineBox | null;
    /** The open box still has to get the cursor. */
    wantsCursor: boolean;
    text: Record<LineBox, string>;
    errors: Record<string, string>;
    sending: SentText[];
    /** A file that new commits changed while the user was writing about it, so its lines have to be chosen again. */
    interrupted: string | null;
}

let nextId = 1;

function isSameSelection(first: LineSelection | null, second: LineSelection | null): boolean {
    return first?.path === second?.path && first?.anchor === second?.anchor && first?.focus === second?.focus;
}

/**
 * The lines selected in a pull request's diff, and what the user is writing about them. There is one selection at a
 * time, in one file.
 */
export function useLineDraft(pullRequestId: number) {
    const { showToast } = useToasts();
    const { draft } = useDraft<LineDraft>(`pull-request:${pullRequestId}:lines`, () => ({
        selection: null,
        patch: null,
        box: null,
        wantsCursor: false,
        text: { ask: '', comment: '' },
        errors: {},
        sending: [],
        interrupted: null,
    }));

    /** The text of a box that is being sent, as long as the box still shows it. */
    function sentFrom(box: LineBox): SentText | undefined {
        return draft.sending.find((sent) => sent.box === box && sent.text === draft.text[box] && isSameSelection(sent.selection, draft.selection));
    }

    /** The button to show as busy, or null when what's in the open box can be sent. */
    const sendingAs = computed(() => (draft.box === null ? null : (sentFrom(draft.box)?.action ?? null)));

    const isWriting = computed(() => draft.box !== null && draft.text[draft.box].trim() !== '');

    /**
     * Select other lines, or none, which closes the box. What is written so far moves along, since the user may have
     * picked the wrong lines. What is being sent belongs to the lines it was written on, so other ones get an empty box.
     */
    function select(selection: LineSelection | null, patch: string | null = null): void {
        for (const box of ['ask', 'comment'] as const) {
            if (sentFrom(box) && !isSameSelection(selection, draft.selection)) {
                draft.text[box] = '';
            }
        }

        draft.selection = selection;
        draft.patch = patch;
        draft.errors = {};

        if (selection === null) {
            draft.box = null;
        } else {
            draft.interrupted = null;
        }
    }

    function openBox(box: LineBox): void {
        if (draft.selection) {
            draft.box = box;
            draft.errors = {};
            focusBox();
        }
    }

    /**
     * Put the cursor in the open box, once it's on the page. A box doesn't take it each time it's drawn, e.g. when its
     * file is expanded: the user can be doing something else by then.
     */
    function focusBox(): void {
        draft.wantsCursor = draft.box !== null;
    }

    /** The text stays for the next time the box is opened. */
    function closeBox(): void {
        draft.box = null;
    }

    /**
     * Let go of lines that are no longer the ones the user selected, because new commits changed the file. What they
     * wrote is kept until they choose the lines again.
     */
    function checkSelection(files: PullRequestFile[]): void {
        const path = draft.selection?.path;

        if (path === undefined || files.find((file) => file.path === path)?.patch === draft.patch) {
            return;
        }

        // What is on its way to the server isn't waiting for other lines. If it's refused, it comes back here.
        const interrupted = isWriting.value && sendingAs.value === null ? path : null;

        select(null);
        draft.interrupted = interrupted;
    }

    /** Coming back to the page, only pick up what the user was in the middle of writing. */
    function resume(): void {
        if (!isWriting.value && draft.interrupted === null) {
            select(null);
            draft.text = { ask: '', comment: '' };
        }

        focusBox();
    }

    /** It was refused after the user had moved on. The box goes back to it, unless they are writing something else. */
    function putBack({ selection, patch, box, text }: SentText): void {
        if (isWriting.value || draft.interrupted !== null) {
            draft.text[box] = [text, draft.text[box]].filter((part) => part.trim() !== '').join('\n\n');

            return;
        }

        select(selection, patch);
        openBox(box);
        draft.text[box] = text;
    }

    async function send(action: LineAction, url: string, data: Record<string, unknown>): Promise<boolean> {
        const box = action === 'ask' ? 'ask' : 'comment';

        if (sentFrom(box)) {
            return false;
        }

        const sent: SentText = { id: nextId++, action, box, text: draft.text[box], selection: draft.selection, patch: draft.patch };

        draft.sending.push(sent);
        draft.errors = {};

        const { accepted, errors } = await sendChange('POST', url, data);
        const isStillInBox = sentFrom(box)?.id === sent.id;

        if (accepted && isStillInBox) {
            draft.text[box] = '';

            if (draft.box === null || draft.box === box) {
                select(null);
            }
        } else if (!accepted) {
            if (!isStillInBox) {
                putBack(sent);
            }

            if (draft.box === box) {
                draft.errors = errors;
            } else {
                Object.values(errors).forEach((message) => showToast('error', message));
            }
        }

        draft.sending = draft.sending.filter(({ id }) => id !== sent.id);

        return accepted;
    }

    /** Post the comment on these lines now, or keep it with the review the user hasn't submitted yet. */
    async function comment(action: 'comment' | 'review', target: QuestionTarget): Promise<void> {
        const accepted = await send(
            action,
            route(action === 'review' ? 'pull-requests.pending-comments.store' : 'pull-requests.comments.store', { pullRequest: pullRequestId }),
            {
                body: draft.text.comment.trim(),
                path: target.path,
                side: target.side,
                start_line: target.startLine,
                line: target.endLine,
                head_sha: target.headSha ?? null,
            },
        );

        if (accepted && action === 'comment') {
            refreshConversation(pullRequestId);
        }
    }

    async function ask(target: QuestionTarget): Promise<void> {
        await send('ask', route('pull-requests.code-questions.store', { pullRequest: pullRequestId }), {
            ...questionData(target),
            prompt: draft.text.ask.trim(),
        });
    }

    return { draft, sendingAs, isWriting, select, openBox, focusBox, closeBox, checkSelection, resume, comment, ask };
}

/** The lines a question is about, the way the server takes them. */
export function questionData(target: QuestionTarget): Record<string, unknown> {
    return {
        path: target.path,
        side: target.side,
        start_line: target.startLine,
        end_line: target.endLine,
        selected_code: target.selectedCode,
        head_sha: target.headSha ?? null,
    };
}
