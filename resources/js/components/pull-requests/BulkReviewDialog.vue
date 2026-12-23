<script setup lang="ts">
import ReviewChoiceFields from '@/components/pull-request/ReviewChoiceFields.vue';
import { failedWithFlash, startReviewRuns } from '@/components/pull-request/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useReviewChoices } from '@/composables/useReviewChoices';
import type { PullRequest } from '@/types';
import { Link } from '@inertiajs/vue3';
import { Bot, Info, Loader2, LoaderCircle, Sparkles } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Confirms AI reviews of the pull requests selected in a list before queueing them, and says which ones already have
 * a review running and are left out.
 */
const props = defineProps<{
    pullRequests: PullRequest[];
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    started: [];
}>();

const processing = ref(false);
const choices = useReviewChoices(open);

const toStart = computed(() => props.pullRequests.filter((pullRequest) => !pullRequest.latest_review_run?.is_active));
const alreadyRunning = computed(() => props.pullRequests.length - toStart.value.length);
const hasEarlierReviews = computed(() => toStart.value.some((pullRequest) => pullRequest.latest_review_run));

function plural(count: number, noun: string): string {
    return `${count} ${noun}${count === 1 ? '' : 's'}`;
}

function confirm(): void {
    startReviewRuns(
        toStart.value.map((pullRequest) => pullRequest.id),
        choices.value,
        {
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
            onSuccess: (page) => {
                if (!failedWithFlash(page)) {
                    open.value = false;
                    emit('started');
                }
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] max-w-2xl overflow-y-auto">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <Bot class="size-5 text-violet-500" />
                    Review {{ plural(pullRequests.length, 'pull request') }} with AI?
                </DialogTitle>
                <DialogDescription>
                    Claude Code reviews each one read-only in the background, with its repository's review prompt. Nothing is written to GitHub until
                    you decide to post it.
                </DialogDescription>
            </DialogHeader>

            <div class="grid gap-2">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-medium tracking-wide text-muted-foreground uppercase">In this order</p>
                    <Link :href="route('settings.review')" class="text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground">
                        Edit the review prompt
                    </Link>
                </div>
                <ol class="max-h-[clamp(6rem,90vh-29rem,18rem)] divide-y overflow-auto rounded-md border text-sm" data-bulk-review-list>
                    <li v-for="pullRequest in pullRequests" :key="pullRequest.id" class="flex min-w-0 items-center gap-3 px-3 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-xs text-muted-foreground">
                                {{ pullRequest.repository?.full_name }}<span class="tabular-nums">#{{ pullRequest.number }}</span>
                            </p>
                            <p class="truncate font-medium" :title="pullRequest.title">{{ pullRequest.title }}</p>
                        </div>
                        <Badge
                            v-if="pullRequest.latest_review_run?.is_active"
                            variant="plain"
                            class="shrink-0 text-violet-700 dark:text-violet-300"
                            title="Claude is already reviewing this pull request, so it's left out"
                        >
                            <LoaderCircle class="animate-spin" />
                            Already reviewing
                        </Badge>
                    </li>
                </ol>
            </div>

            <ReviewChoiceFields v-model="choices" />

            <p
                v-if="hasEarlierReviews"
                class="flex items-start gap-2 rounded-md bg-sky-50 p-3 text-xs text-sky-900 dark:bg-sky-500/10 dark:text-sky-200"
            >
                <Info class="mt-px size-4 shrink-0" />
                Where Claude reviewed a pull request before, its earlier findings and your decisions are sent along, so it re-checks them instead of
                repeating them.
            </p>

            <DialogFooter class="items-center gap-2">
                <p v-if="alreadyRunning > 0" class="mr-auto text-xs text-muted-foreground">
                    {{ alreadyRunning === 1 ? '1 already has' : `${alreadyRunning} already have` }} an AI review running and
                    {{ alreadyRunning === 1 ? 'is' : 'are' }} left out.
                </p>
                <Button variant="outline" @click="open = false">Cancel</Button>
                <Button :disabled="processing || toStart.length === 0" @click="confirm">
                    <Loader2 v-if="processing" class="animate-spin" />
                    <Sparkles v-else />
                    Start {{ plural(toStart.length, 'review') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
