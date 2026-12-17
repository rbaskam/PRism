<script setup lang="ts">
import { computed } from 'vue';
import { splitCodeSpans } from './markdown';

/**
 * A finding's title. Claude puts the names of functions, files and settings between backticks, and they are shown as
 * code here, the way they are in the finding's body. The title is split into text and code and each part goes
 * through the template, so nothing Claude wrote is ever treated as HTML.
 */
const props = defineProps<{
    title: string;
}>();

const parts = computed(() => splitCodeSpans(props.title));
</script>

<template>
    <span class="wrap-anywhere" data-finding-title>
        <template v-for="(part, index) in parts" :key="index">
            <code v-if="part.isCode" class="rounded bg-muted px-1 py-px font-mono text-[0.9em]">{{ part.text }}</code>
            <template v-else>{{ part.text }}</template>
        </template>
    </span>
</template>
