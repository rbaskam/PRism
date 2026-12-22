<script setup lang="ts">
import { computed } from 'vue';

/**
 * A file, with its line when there is one. When the path doesn't fit, its folders are cut short and the file name and
 * line stay, since they are what tells one from the next. A file name too long to fit by itself is cut short as well.
 * The whole path is in the tooltip.
 */
const props = withDefaults(
    defineProps<{
        path: string;
        line?: number | null;
        /** Styles for the file name and line, to make them stand out from the folders. */
        nameClass?: string;
    }>(),
    { line: null, nameClass: undefined },
);

const nameStart = computed(() => props.path.lastIndexOf('/') + 1);
</script>

<template>
    <span class="flex max-w-full min-w-0 font-mono" :title="line ? `${path}:${line}` : path">
        <span class="flex min-w-0">
            <span v-if="nameStart > 0" class="min-w-0 truncate">{{ path.slice(0, nameStart) }}</span>
            <span class="max-w-full shrink-0 truncate" :class="nameClass">{{ path.slice(nameStart) }}</span>
        </span>
        <span v-if="line" class="shrink-0" :class="nameClass">:{{ line }}</span>
    </span>
</template>
