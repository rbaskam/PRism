<script setup lang="ts">
import type { ReviewRun } from '@/types';
import { findingTrendStyles } from './utils';

/**
 * What a completed AI review found compared with the one before: findings that are new, ones still present and ones
 * that were resolved. The swatches match the review history chart.
 */
defineProps<{
    run: Pick<ReviewRun, 'new_findings_count' | 'repeated_findings_count' | 'resolved_findings_count'>;
}>();
</script>

<template>
    <span class="inline-flex flex-wrap items-center gap-x-4 gap-y-1" data-finding-counts>
        <span class="inline-flex items-center gap-1.5">
            <span class="size-2 shrink-0 rounded-[2px]" :class="findingTrendStyles.new.swatch" aria-hidden="true" />
            <span
                ><span class="font-semibold tabular-nums text-foreground">{{ run.new_findings_count }}</span> new</span
            >
        </span>
        <span class="inline-flex items-center gap-1.5">
            <span class="size-2 shrink-0 rounded-[2px]" :class="findingTrendStyles.repeated.swatch" aria-hidden="true" />
            <span
                ><span class="font-semibold tabular-nums text-foreground">{{ run.repeated_findings_count }}</span> still present</span
            >
        </span>
        <span class="inline-flex items-center gap-1.5">
            <span class="size-2 shrink-0 rounded-[2px]" :class="findingTrendStyles.resolved.swatch" aria-hidden="true" />
            <span
                ><span class="font-semibold tabular-nums text-foreground">{{ run.resolved_findings_count }}</span> resolved</span
            >
        </span>
    </span>
</template>
