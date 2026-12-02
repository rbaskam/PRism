<script setup lang="ts">
import { useClaudeActivity } from '@/composables/useClaudeActivity';

/**
 * One mark per review runner, filled while it's busy. It only draws what the text beside it says ("1 of 2 runners
 * busy"), so screen readers skip it.
 */
const { running, slots, busyLabel } = useClaudeActivity();
</script>

<template>
    <span class="inline-flex shrink-0 items-center gap-0.5" data-runner-slots :title="busyLabel" aria-hidden="true">
        <span
            v-for="slot in slots"
            :key="slot"
            class="h-2 w-4 rounded-sm"
            :class="slot <= running.length ? 'bg-violet-500' : 'border border-dashed border-muted-foreground/60'"
            :data-busy="slot <= running.length"
        />
    </span>
</template>
