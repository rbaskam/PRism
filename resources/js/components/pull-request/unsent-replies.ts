import { useDraft } from '@/composables/useDraft';

/** A reply to a review thread, or (without inReplyTo) a comment on the pull request, that isn't posted yet. */
export function useUnsentReply(pullRequestId: number, inReplyTo: number | null) {
    return useDraft(`pull-request:${pullRequestId}:reply:${inReplyTo ?? 'conversation'}`, () => ({
        body: '',
        /** What to tell Claude when it drafts the reply. */
        instructions: '',
        dismissedDraftId: null as number | null,
    }));
}

/** A follow-up in a question thread that isn't asked yet. */
export function useUnsentFollowUp(questionId: number) {
    return useDraft(`question:${questionId}:follow-up`, () => ({
        prompt: '',
        /** Cancelling closes the box and keeps the text for the next time it's opened. */
        isOpen: false,
    }));
}
