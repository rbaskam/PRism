<script setup lang="ts">
import type { PullRequestLabel } from '@/types';
import { computed } from 'vue';

const props = defineProps<{ label: PullRequestLabel }>();

/** GitHub sends label colours as hex without the leading "#". */
const color = computed(() => {
    const hex = (props.label.color ?? '').replace(/^#/, '');

    return /^[0-9a-f]{6}$/i.test(hex) ? `#${hex}` : null;
});
</script>

<template>
    <span
        class="inline-flex max-w-40 items-center gap-1 rounded-full border px-1.5 text-[0.6875rem] leading-[1.125rem] text-muted-foreground"
        :style="color ? { borderColor: `${color}80` } : undefined"
        :title="label.name"
    >
        <span class="size-2 shrink-0 rounded-full bg-muted-foreground/40" :style="color ? { backgroundColor: color } : undefined" />
        <span class="truncate">{{ label.name }}</span>
    </span>
</template>
