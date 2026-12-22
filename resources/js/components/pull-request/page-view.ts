import { useDraft } from '@/composables/useDraft';
import { computed, type WritableComputedRef } from 'vue';

export type PullRequestDialog = 'review' | 'fix' | 'post-finding';

interface PageView {
    tab: string | null;
    dialog: PullRequestDialog | null;
    /** The finding the "Post to PR" dialog is about. */
    findingId: number | null;
}

const nothingOpen = (): PageView => ({ tab: null, dialog: null, findingId: null });

/** That of the pull request the user has open, or had open when the app locked itself. */
let lastView: PageView | null = null;

/** What is open on a pull request's page: its tab and dialog. */
export function usePageView(pullRequestId: number): PageView {
    lastView = useDraft<PageView>(`pull-request:${pullRequestId}:view`, nothingOpen).draft;

    return lastView;
}

/** Unlocking the app then opens the page as asked, rather than the way the user left it. What they wrote stays. */
export function forgetPageView(): void {
    if (lastView) {
        Object.assign(lastView, nothingOpen());
    }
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
