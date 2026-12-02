import type { ClaudeTask, SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * What Claude's review runners are doing right now, from the props every page shares: the work in progress, the work
 * waiting for a free runner (next to start first) and how many runners there are.
 */
export function useClaudeActivity() {
    const page = usePage<SharedData>();

    const running = computed<ClaudeTask[]>(() => page.props.claudeActivity?.running ?? []);
    const queued = computed<ClaudeTask[]>(() => page.props.claudeActivity?.queued ?? []);
    const runners = computed(() => page.props.claudeActivity?.runners ?? 1);

    /** A runner the setting no longer counts still finishes its job, so more can be busy than the setting says. */
    const slots = computed(() => Math.max(runners.value, running.value.length));
    const freeRunners = computed(() => Math.max(0, runners.value - running.value.length));

    /** "1 of 2 runners busy" */
    const busyLabel = computed(() => `${running.value.length} of ${slots.value} runner${slots.value === 1 ? '' : 's'} busy`);

    /** Where a pull request's queued review stands in line (1 = next), or null when it isn't waiting. */
    function reviewQueuePosition(pullRequestId: number): number | null {
        const index = queued.value.findIndex((task) => task.kind === 'review' && task.pull_request_id === pullRequestId);

        return index === -1 ? null : index + 1;
    }

    return { running, queued, runners, slots, freeRunners, busyLabel, reviewQueuePosition };
}
