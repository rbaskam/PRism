<script setup lang="ts">
import type { ReviewRun } from '@/types';
import { computed, ref } from 'vue';
import { findingTrendStyles, formatDateTime } from './utils';

/**
 * How the findings changed from one AI review to the next, oldest on the left: above the line, the findings each review
 * reported (the ones still present, with the new ones on top); below it, the ones that review saw resolved.
 * Hovering a review, or moving to it with the arrow keys, spells its numbers out. The list of reviews underneath has
 * the same numbers as text.
 */
const props = defineProps<{
    /** Newest first, as the page sends them. */
    reviewRuns: ReviewRun[];
}>();

/** More reviews than this would be too thin to read; the latest ones matter most. */
const MAX_REVIEWS = 12;
const PLOT_HEIGHT = 112;

const runs = computed(() =>
    props.reviewRuns
        .filter((run) => run.status === 'completed')
        .slice(0, MAX_REVIEWS)
        .reverse(),
);

/** The tallest stack above the line and the deepest below it share one scale, so a finding is the same height in both. */
const mostReported = computed(() => Math.max(0, ...runs.value.map((run) => run.new_findings_count + run.repeated_findings_count)));
const mostResolved = computed(() => Math.max(0, ...runs.value.map((run) => run.resolved_findings_count)));
const reportedHeight = computed(() => {
    const total = mostReported.value + mostResolved.value;

    return total === 0 ? PLOT_HEIGHT : Math.round((PLOT_HEIGHT * mostReported.value) / total);
});
const resolvedHeight = computed(() => PLOT_HEIGHT - reportedHeight.value);

function share(count: number, most: number): string {
    return most === 0 ? '0%' : `${(count / most) * 100}%`;
}

const active = ref<number | null>(null);

/** The review the readout describes: the one pointed at, or else the latest. */
const described = computed(() => runs.value[active.value ?? runs.value.length - 1] ?? null);

/** What the review reported. How many findings are open now is in the tab above: the user dismisses some, and posts others. */
const readout = computed(() => {
    const run = described.value;

    if (!run) {
        return '';
    }

    const when = active.value === null ? 'Latest review' : formatDateTime(run.finished_at ?? run.created_at);

    return `${when}: ${run.new_findings_count} new, ${run.repeated_findings_count} still present, ${run.resolved_findings_count} resolved`;
});

function move(step: number): void {
    const last = runs.value.length - 1;

    active.value = Math.min(last, Math.max(0, (active.value ?? last) + step));
}

function shortDate(run: ReviewRun): string {
    const at = run.finished_at ?? run.created_at;

    return at ? new Date(at).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : '';
}
</script>

<template>
    <section v-if="runs.length >= 2" class="rounded-lg border bg-card px-4 py-3 text-card-foreground" data-review-trend>
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h3 class="text-sm font-medium">Findings after each review</h3>
            <ul class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground" aria-label="Legend">
                <li v-for="style in findingTrendStyles" :key="style.label" class="inline-flex items-center gap-1.5">
                    <span class="size-2 shrink-0 rounded-[2px]" :class="style.swatch" aria-hidden="true" />
                    {{ style.label }}
                </li>
            </ul>
        </div>

        <p class="mt-1 text-xs text-muted-foreground" aria-live="polite" data-review-trend-readout>{{ readout }}</p>

        <div
            class="relative mt-3 flex gap-1 rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-4 focus-visible:ring-offset-card focus-visible:outline-hidden"
            tabindex="0"
            role="group"
            :aria-label="`Findings after each of the last ${runs.length} completed reviews, oldest first. Use the left and right arrow keys to read each one.`"
            @keydown.left.prevent="move(-1)"
            @keydown.right.prevent="move(1)"
            @blur="active = null"
            @mouseleave="active = null"
        >
            <!-- The line the reported findings stand on and the resolved ones hang from. -->
            <span class="pointer-events-none absolute inset-x-0 h-px bg-border" :style="{ top: `${reportedHeight}px` }" aria-hidden="true" />

            <div
                v-for="(run, index) in runs"
                :key="run.id"
                class="flex max-w-14 min-w-0 flex-1 flex-col items-center rounded-sm"
                :class="{ 'bg-muted/60': active === index }"
                data-review-trend-column
                @mouseenter="active = index"
            >
                <div class="flex w-full max-w-6 flex-col justify-end gap-0.5 pb-px" :style="{ height: `${reportedHeight}px` }">
                    <span
                        v-if="run.new_findings_count > 0"
                        class="min-h-1 rounded-t"
                        :class="findingTrendStyles.new.swatch"
                        :style="{ height: share(run.new_findings_count, mostReported) }"
                    />
                    <span
                        v-if="run.repeated_findings_count > 0"
                        class="min-h-1"
                        :class="[findingTrendStyles.repeated.swatch, { 'rounded-t': run.new_findings_count === 0 }]"
                        :style="{ height: share(run.repeated_findings_count, mostReported) }"
                    />
                </div>
                <div class="flex w-full max-w-6 flex-col pt-0.5" :style="{ height: `${resolvedHeight}px` }">
                    <span
                        v-if="run.resolved_findings_count > 0"
                        class="min-h-1 rounded-b"
                        :class="findingTrendStyles.resolved.swatch"
                        :style="{ height: share(run.resolved_findings_count, mostResolved) }"
                    />
                </div>
                <span class="mt-1 h-4 text-[0.625rem] leading-4 whitespace-nowrap text-muted-foreground" aria-hidden="true">
                    {{ index === 0 || index === runs.length - 1 ? shortDate(run) : '' }}
                </span>
            </div>
        </div>
    </section>
</template>
