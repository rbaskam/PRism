import { forgetPageView } from '@/components/pull-request/page-view';
import { isLocked } from '@/composables/useDraft';
import { useQuickSwitcher } from '@/composables/useQuickSwitcher';
import { router } from '@inertiajs/vue3';

declare global {
    interface Window {
        /** What NativePHP offers the pages of the desktop app. Missing in a browser. */
        Native?: { on: <T>(event: string, callback: (payload: T) => void) => void };
    }
}

/**
 * Goes to the page the desktop app asks for, e.g. when the user clicks a notification (see App\Events\PageRequested).
 * While the app is locked, that's where unlocking it leads. The lock screen stays as it is, with what the user has
 * typed of their PIN by the time the server answers.
 */
export function followDesktopRequests(): void {
    const quickSwitcher = useQuickSwitcher();

    window.Native?.on<{ url: string }>('App\\Events\\PageRequested', ({ url }) => {
        router.visit(url, {
            preserveState: isLocked(),
            onStart: () => {
                quickSwitcher.close();
                forgetPageView();
            },
        });
    });
}
