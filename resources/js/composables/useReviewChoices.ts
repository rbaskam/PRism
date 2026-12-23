import type { ReviewChoices } from '@/components/pull-request/utils';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { ref, watch, type Ref } from 'vue';

/**
 * What a dialog starts a review with: the effort from Settings → Claude and no ultracode, until the user picks something
 * else. Every time the dialog opens it starts from there again, so a costly choice is never left on from the last time.
 */
export function useReviewChoices(open: Ref<boolean>): Ref<ReviewChoices> {
    const page = usePage<SharedData>();
    const defaults = (): ReviewChoices => ({ effort: page.props.claude.effort, ultracode: false });
    const choices = ref(defaults());

    watch(open, (isOpen) => {
        if (isOpen) {
            choices.value = defaults();
        }
    });

    return choices;
}
