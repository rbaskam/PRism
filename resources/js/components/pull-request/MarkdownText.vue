<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { computed } from 'vue';
import GithubMarkdown from './GithubMarkdown.vue';
import { renderMarkdown } from './markdown';

/**
 * Markdown written by Claude (plain text). It is escaped and rendered with the small renderer in markdown.ts,
 * never inserted as raw HTML.
 *
 * Its running text keeps a readable line length however wide the space is: a review summary across a whole card ran
 * to 160 characters a line, which is hard to follow from one line to the next.
 */
const props = defineProps<{
    text: string;
    class?: HTMLAttributes['class'];
}>();

const html = computed(() => renderMarkdown(props.text));
</script>

<template>
    <GithubMarkdown :html="html" :class="props.class" limit-line-length />
</template>
