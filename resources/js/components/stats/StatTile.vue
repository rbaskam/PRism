<script setup lang="ts">
/**
 * One headline number on the Stats page, with what it counts above it and an optional line of detail below. Goes
 * inside a <dl>.
 */
defineProps<{
    label: string;
    value: string | number;
    hint?: string | null;
    /** There is nothing to count yet, so the number is drawn quietly. */
    isEmpty?: boolean;
}>();
</script>

<template>
    <div class="flex min-w-0 flex-col gap-1.5 rounded-lg border bg-card px-3 py-2.5 text-card-foreground shadow-xs" data-stat>
        <dt class="text-xs leading-tight font-medium text-muted-foreground">{{ label }}</dt>
        <dd class="text-2xl leading-none font-semibold tabular-nums" :class="{ 'text-muted-foreground/50': isEmpty }">{{ value }}</dd>
        <dd v-if="hint" class="text-[0.6875rem] leading-tight text-muted-foreground">{{ hint }}</dd>
    </div>
</template>
