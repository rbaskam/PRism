<script setup lang="ts">
import type { ReviewFinding } from '@/types';
import { computed } from 'vue';
import { findingLocation, findingLocationParts } from './utils';

/**
 * Where a finding is: its file and line. When the path doesn't fit, its folders are cut short and the file name and
 * line stay, since they are what tells one finding from the next. A file name too long to fit by itself is cut short
 * as well. The whole path is in the tooltip.
 */
const props = withDefaults(
    defineProps<{
        finding: Pick<ReviewFinding, 'path' | 'line'>;
        /** The finding is resolved or dismissed, so its file name is as quiet as the rest of the row. */
        dimmed?: boolean;
    }>(),
    { dimmed: false },
);

const parts = computed(() => findingLocationParts(props.finding));
</script>

<template>
    <span v-if="parts" class="flex max-w-full min-w-0 overflow-hidden font-mono" :title="findingLocation(finding) ?? undefined" data-finding-location>
        <span v-if="parts.directory" class="min-w-0 truncate">{{ parts.directory }}</span>
        <span class="max-w-full shrink-0 truncate" :class="{ 'text-foreground/80': !dimmed }">{{ parts.file }}</span>
    </span>
</template>
