<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { attentionStyles } from '@/lib/pull-requests';
import type { PullRequest } from '@/types';
import { MessageSquare } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * The pull request's header in one line, at the top of the window once the header itself has scrolled away: which pull
 * request this is, where it stands, and the way to review it. It takes no room in the page, so nothing moves when it
 * appears. Its height is --pull-request-bar-height, which the page sets for whatever else sticks to the top.
 */
const props = defineProps<{
    pullRequest: PullRequest;
    visible: boolean;
}>();

const emit = defineEmits<{
    review: [];
}>();

const attention = computed(() => attentionStyles[props.pullRequest.attention]);

function backToTop(): void {
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
</script>

<template>
    <div class="sticky top-0 z-30 h-0">
        <div v-if="visible" class="h-(--pull-request-bar-height) border-b bg-background" data-pull-request-bar>
            <div class="mx-auto flex h-full w-full max-w-6xl items-center gap-3 px-4 md:px-6">
                <button type="button" class="min-w-0 truncate text-left text-sm font-medium" title="Back to the top" @click="backToTop">
                    <span class="font-normal text-muted-foreground">#{{ pullRequest.number }}</span>
                    {{ pullRequest.title }}
                </button>
                <Badge :variant="attention.badge" class="shrink-0">
                    <span class="size-1.5 rounded-full" :class="attention.dot" />
                    {{ attention.label }}
                </Badge>
                <Button size="sm" class="ml-auto h-7 shrink-0 text-xs" @click="emit('review')">
                    <MessageSquare />
                    Review
                </Button>
            </div>
        </div>
    </div>
</template>
