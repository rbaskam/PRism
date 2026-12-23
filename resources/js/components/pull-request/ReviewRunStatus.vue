<script setup lang="ts">
import RunnerSlots from '@/components/RunnerSlots.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useClaudeActivity } from '@/composables/useClaudeActivity';
import { useClock } from '@/composables/useClock';
import { formatDuration, formatLongDuration, ordinal, timeAgo } from '@/lib/pull-requests';
import type { PullRequest, ReviewRun, TypicalReviewDuration } from '@/types';
import { useNow } from '@vueuse/core';
import { AlertTriangle, Ban, Bot, Clock, GitCommitHorizontal, Info, Loader2, RotateCcw, X, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import ElapsedTime from './ElapsedTime.vue';
import FindingCounts from './FindingCounts.vue';
import MarkdownText from './MarkdownText.vue';
import RunReviewButton from './RunReviewButton.vue';
import {
    cancelReviewRun,
    formatCost,
    formatDateTime,
    isReviewOutOfDate,
    latestCompletedReviewRun,
    reviewRunSetup,
    runStartedAt,
    shortSha,
    startReviewRun,
    verdictStyles,
} from './utils';

/**
 * Where the AI review stands: queued (with its place in line) or running (with a live timer, how long reviews usually
 * take, and a way to cancel it), failed, cancelled, or the latest result.
 */
const props = withDefaults(
    defineProps<{
        pullRequest: PullRequest;
        reviewRuns: ReviewRun[];
        canRunReview: boolean;
        /** The prompt a new review would run with, shown before it starts. */
        reviewPrompt: string;
        /** How long reviews usually take; null until enough have finished to say. */
        typicalReviewDuration?: TypicalReviewDuration | null;
    }>(),
    { typicalReviewDuration: null },
);

const latestRun = computed<ReviewRun | null>(() => props.reviewRuns[0] ?? null);
const latestCompletedRun = computed<ReviewRun | null>(() => latestCompletedReviewRun(props.reviewRuns));

const headMovedSinceReview = computed(() => isReviewOutOfDate(props.pullRequest, props.reviewRuns));
/** A newer review is already waiting or running, so there is nothing to start. */
const isReviewOnItsWay = computed(() => latestRun.value?.is_active === true);

const { freeRunners, busyLabel, reviewQueuePosition } = useClaudeActivity();
/** The "5 minutes ago" labels move on as time passes, in step with the header and the sidebar. */
const clock = useClock();

/**
 * Reviews share the runners with questions, reply drafts and code changes, so the review's place in line counts those
 * too. Work at the front of the line starts as soon as a runner picks it up.
 */
const queuedHeadline = computed(() => {
    const position = reviewQueuePosition(props.pullRequest.id);

    if (position === null) {
        return 'Queued — waiting for a free review runner';
    }

    const afterFreeRunners = position - freeRunners.value;

    if (afterFreeRunners <= 0) {
        return 'Queued — starting any moment';
    }

    return afterFreeRunners === 1 ? 'Queued — next in line' : `Queued — ${ordinal(afterFreeRunners)} in line`;
});

/** An ultracode review takes far longer than the others, so how long those usually take says nothing about it. */
const typicalDuration = computed(() => (latestRun.value?.ultracode ? null : props.typicalReviewDuration));

/** "Reviews of this repository usually take about 3m." */
const typicalDurationText = computed(() => {
    const typical = typicalDuration.value;

    if (!typical) {
        return null;
    }

    const subject = typical.scope === 'repository' ? 'Reviews of this repository' : 'Reviews';

    return `${subject} usually take about ${formatLongDuration(typical.duration_ms)}.`;
});

const now = useNow({ interval: 1000 });

/** How far the running review is through the time reviews usually take. It is a guide, not a promise. */
const runningProgress = computed(() => {
    const run = latestRun.value;
    const typical = typicalDuration.value?.duration_ms;
    const startedAt = run?.status === 'running' ? runStartedAt(run) : null;

    if (!typical || !startedAt) {
        return null;
    }

    const elapsed = Math.max(0, now.value.getTime() - new Date(startedAt).getTime());

    return { percentage: Math.min(100, Math.round((elapsed / typical) * 100)), isTakingLonger: elapsed > typical };
});

const retrying = ref(false);

/** Runs a failed review again just as it was. */
function retry(run: ReviewRun): void {
    startReviewRun(props.pullRequest.id, run, {
        onStart: () => (retrying.value = true),
        onFinish: () => (retrying.value = false),
    });
}

const cancelling = ref(false);

function cancel(run: ReviewRun): void {
    cancelReviewRun(run.id, {
        onStart: () => (cancelling.value = true),
        onFinish: () => (cancelling.value = false),
    });
}
</script>

<template>
    <div v-if="latestRun" class="flex flex-col gap-3">
        <div
            v-if="latestRun.status === 'queued'"
            class="flex items-center gap-3 rounded-lg border border-dashed px-4 py-3 text-sm"
            role="status"
            aria-live="polite"
        >
            <Clock class="size-4 shrink-0 animate-pulse text-muted-foreground" />
            <div class="space-y-1 min-w-0 flex-1">
                <p class="font-medium" data-queue-position>{{ queuedHeadline }}</p>
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                    <span class="inline-flex items-center gap-1.5">
                        <RunnerSlots />
                        {{ busyLabel }}
                    </span>
                    <span v-if="typicalDurationText" data-typical-duration>{{ typicalDurationText }}</span>
                </p>
            </div>
            <span class="shrink-0 text-xs text-muted-foreground"><ElapsedTime :since="runStartedAt(latestRun)" /></span>
            <Button size="sm" variant="outline" class="shrink-0" :disabled="cancelling" @click="cancel(latestRun)">
                <Loader2 v-if="cancelling" class="animate-spin" />
                <X v-else />
                Cancel review
            </Button>
        </div>

        <div
            v-else-if="latestRun.status === 'running'"
            class="flex items-center gap-3 rounded-lg border border-violet-300 bg-violet-50 px-4 py-3 text-sm text-violet-950 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-100"
            role="status"
            aria-live="polite"
        >
            <Loader2 class="size-4 shrink-0 animate-spin text-violet-500" />
            <div class="space-y-1 min-w-0">
                <p class="font-medium">
                    {{ latestRun.ultracode ? 'Claude is reviewing with ultracode…' : 'Claude is reviewing…' }} (<ElapsedTime
                        :since="runStartedAt(latestRun)"
                    />)
                </p>
                <p v-if="latestRun.ultracode" class="text-xs opacity-75">Several agents are working on it, so this can take a while.</p>
                <template v-if="runningProgress && typicalDurationText">
                    <p class="text-xs opacity-75" data-typical-duration>
                        {{ runningProgress.isTakingLonger ? `This one is taking longer than usual. ${typicalDurationText}` : typicalDurationText }}
                    </p>
                    <div class="h-1 w-48 max-w-full overflow-hidden rounded-full bg-violet-200 dark:bg-violet-500/25" aria-hidden="true">
                        <div
                            class="h-full rounded-full bg-violet-500 transition-[width] duration-1000 ease-linear motion-reduce:transition-none"
                            :class="{ 'animate-pulse': runningProgress.isTakingLonger }"
                            :style="{ width: `${runningProgress.percentage}%` }"
                        />
                    </div>
                </template>
            </div>
            <span class="ml-auto hidden text-xs opacity-75 xl:inline">Findings appear here when it finishes. You can keep working.</span>
            <Button
                size="sm"
                variant="outline"
                class="ml-auto shrink-0 border-violet-300 bg-transparent hover:bg-violet-100 xl:ml-0 dark:border-violet-500/40 dark:hover:bg-violet-500/20"
                :disabled="cancelling"
                @click="cancel(latestRun)"
            >
                <Loader2 v-if="cancelling" class="animate-spin" />
                <X v-else />
                Cancel review
            </Button>
        </div>

        <div
            v-else-if="latestRun.status === 'failed'"
            class="flex items-start gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200"
            role="alert"
        >
            <XCircle class="mt-0.5 size-4 shrink-0" />
            <div class="space-y-1 min-w-0 flex-1">
                <p class="font-medium">
                    The AI review failed
                    <span class="font-normal opacity-75" :title="formatDateTime(latestRun.finished_at ?? latestRun.created_at)">
                        {{ timeAgo(latestRun.finished_at ?? latestRun.created_at, clock) }}
                    </span>
                </p>
                <p v-if="latestRun.error" class="max-h-40 overflow-auto font-mono text-xs wrap-break-word whitespace-pre-wrap">
                    {{ latestRun.error }}
                </p>
            </div>
            <Button
                v-if="canRunReview"
                size="sm"
                variant="outline"
                class="shrink-0 border-red-300 bg-transparent hover:bg-red-100 dark:border-red-500/40 dark:hover:bg-red-500/20"
                :disabled="retrying"
                @click="retry(latestRun)"
            >
                <Loader2 v-if="retrying" class="animate-spin" />
                <RotateCcw v-else />
                {{ latestRun.ultracode ? 'Try again with ultracode' : 'Try again' }}
            </Button>
        </div>

        <div
            v-else-if="latestRun.status === 'cancelled'"
            class="flex items-center gap-3 rounded-lg border border-dashed px-4 py-3 text-sm text-muted-foreground"
            role="status"
        >
            <Ban class="size-4 shrink-0" />
            <p class="font-medium text-foreground">
                AI review cancelled
                <span class="font-normal text-muted-foreground" :title="formatDateTime(latestRun.finished_at ?? latestRun.created_at)">
                    {{ timeAgo(latestRun.finished_at ?? latestRun.created_at, clock) }}
                </span>
            </p>
        </div>

        <section v-if="latestCompletedRun" class="rounded-lg border bg-card text-card-foreground">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <Bot class="size-4 text-violet-500" />
                    <h3 class="text-sm font-medium">{{ latestCompletedRun === latestRun ? 'Latest AI review' : 'Last completed AI review' }}</h3>
                    <Badge v-if="latestCompletedRun.verdict" :variant="verdictStyles[latestCompletedRun.verdict].badge">
                        {{ verdictStyles[latestCompletedRun.verdict].label }}
                    </Badge>
                </div>
                <div class="flex items-center gap-2 text-xs text-muted-foreground">
                    <span v-if="latestCompletedRun.head_sha" class="inline-flex items-center gap-1 font-mono" title="Commit that was reviewed">
                        <GitCommitHorizontal class="size-3.5" />
                        {{ shortSha(latestCompletedRun.head_sha) }}
                    </span>
                    <span v-if="latestCompletedRun.finished_at" :title="formatDateTime(latestCompletedRun.finished_at)">
                        {{ timeAgo(latestCompletedRun.finished_at, clock) }}
                    </span>
                </div>
            </div>

            <!--
                Said before the summary, not after it: what follows describes an older commit, which is worth knowing
                before reading it. The way to bring it up to date sits in the same line.
            -->
            <div
                v-if="headMovedSinceReview"
                class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200"
                data-review-out-of-date
            >
                <AlertTriangle class="size-4 shrink-0" />
                <p class="min-w-0 grow basis-64">
                    New commits were pushed after this review.
                    <template v-if="!isReviewOnItsWay">Re-run it to check them.</template>
                </p>
                <RunReviewButton
                    v-if="canRunReview && !isReviewOnItsWay"
                    :pull-request-id="pullRequest.id"
                    :review-prompt="reviewPrompt"
                    :can-run-review="canRunReview"
                    has-runs
                    :is-running="false"
                    :repository="pullRequest.repository"
                    variant="outline"
                    button-class="h-7 border-amber-300 bg-transparent px-2.5 text-xs hover:bg-amber-100 hover:text-amber-950 dark:border-amber-500/40 dark:hover:bg-amber-500/20 dark:hover:text-amber-100 [&_svg]:size-3.5"
                />
            </div>

            <p
                v-if="latestCompletedRun.checkout_failed"
                class="flex items-start gap-2 border-b px-4 py-2 text-xs text-muted-foreground"
                data-checkout-failed
            >
                <Info class="mt-px size-3.5 shrink-0" />
                <span>
                    PRism couldn't prepare your local checkout for this review, so Claude worked from the diff alone and may have missed code around
                    it. This also happens when commits are pushed while a review waits to start.
                </span>
            </p>

            <MarkdownText v-if="latestCompletedRun.summary" :text="latestCompletedRun.summary" class="px-4 py-3" />

            <div class="flex flex-wrap items-center gap-x-5 gap-y-1 border-t px-4 py-2 text-xs text-muted-foreground">
                <FindingCounts :run="latestCompletedRun" />
                <span v-if="latestCompletedRun.cost_usd != null" class="tabular-nums">{{ formatCost(latestCompletedRun.cost_usd) }}</span>
                <span v-if="latestCompletedRun.duration_ms != null" class="tabular-nums">{{ formatDuration(latestCompletedRun.duration_ms) }}</span>
                <span v-if="reviewRunSetup(latestCompletedRun)" class="font-mono" data-review-setup>{{ reviewRunSetup(latestCompletedRun) }}</span>
            </div>
        </section>
    </div>
</template>
