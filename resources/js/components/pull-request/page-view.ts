import { useDraft } from '@/composables/useDraft';
import { computed, type WritableComputedRef } from 'vue';

export type PullRequestDialog = 'review' | 'fix' | 'post-finding';

interface PageView {
    tab: string | null;
    dialog: PullRequestDialog | null;
    /** The finding the "Post to PR" dialog is about. */
    findingId: number | null;
}

/** What is open on a pull request's page: its tab and dialog. */
export function usePageView(pullRequestId: number): PageView {
    return useDraft<PageView>(`pull-request:${pullRequestId}:view`, () => ({ tab: null, dialog: null, findingId: null })).draft;
}

/** Whether one of the page's dialogs is open. */
export function useDialog(pullRequestId: number, dialog: PullRequestDialog): WritableComputedRef<boolean> {
    const view = usePageView(pullRequestId);

    return computed({
        get: () => view.dialog === dialog,
        set: (isOpen) => {
            if (isOpen) {
                view.dialog = dialog;
            } else if (view.dialog === dialog) {
                view.dialog = null;
            }
        },
    });
}
