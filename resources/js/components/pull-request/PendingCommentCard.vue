<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { useDraft } from '@/composables/useDraft';
import { sendChange } from '@/lib/changes';
import type { PendingReviewComment } from '@/types';
import { Clock, Loader2, Pencil, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { formatLineRange } from './diff';
import EarlierCommitBadge from './EarlierCommitBadge.vue';
import FilePath from './FilePath.vue';
import MarkdownText from './MarkdownText.vue';
import { isOnEarlierCommit } from './utils';

/**
 * A comment waiting to be posted with the user's review, shown under the lines it's on. It can be edited or removed
 * until the review is submitted.
 */
const props = withDefaults(
    defineProps<{
        comment: PendingReviewComment;
        /** Show the file and lines, for comments listed away from their lines. */
        showLocation?: boolean;
        /** The commit on screen, to say when the comment was written on an earlier one. */
        headSha?: string | null;
    }>(),
    {
        showLocation: false,
        headSha: null,
    },
);

/** The new text while the comment is being edited. */
const {
    draft: edit,
    isSending,
    errors,
    send,
    reset,
} = useDraft(`pending-comment:${props.comment.id}`, () => ({
    body: null as string | null,
}));
const isBlank = computed(() => (edit.body ?? '').trim() === '');
const removing = ref(false);

async function save(): Promise<void> {
    if (isBlank.value) {
        return;
    }

    if (await send('PATCH', route('pending-comments.update', { pendingComment: props.comment.id }), { body: edit.body?.trim() })) {
        reset();
    }
}

async function remove(): Promise<void> {
    removing.value = true;
    await sendChange('DELETE', route('pending-comments.destroy', { pendingComment: props.comment.id }));
    removing.value = false;
}

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        save();
    } else if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        reset();
    }
}
</script>

<template>
    <div class="overflow-hidden rounded-lg border border-dashed border-primary/50 bg-card text-card-foreground" :data-pending-comment-id="comment.id">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b px-3 py-2">
            <Badge variant="outline" class="border-primary/50 px-1.5 text-[0.625rem] text-foreground">
                <Clock />
                Pending
            </Badge>
            <FilePath v-if="showLocation" :path="comment.path" class="text-xs text-muted-foreground" />
            <span class="min-w-0 truncate text-xs text-muted-foreground">
                {{ formatLineRange(comment.start_line ?? comment.line, comment.line) }}{{ comment.side === 'LEFT' ? ' (removed code)' : '' }}
                · posted when you submit your review
            </span>
            <EarlierCommitBadge v-if="isOnEarlierCommit(comment, headSha)" />
            <div v-if="edit.body === null" class="ml-auto flex items-center gap-1">
                <Button
                    variant="ghost"
                    size="icon"
                    class="size-7 [&_svg]:size-3.5"
                    title="Edit"
                    aria-label="Edit pending comment"
                    @click="edit.body = comment.body"
                >
                    <Pencil />
                </Button>
                <Button
                    variant="ghost"
                    size="icon"
                    class="size-7 hover:text-red-600 dark:hover:text-red-400 [&_svg]:size-3.5"
                    title="Remove from review"
                    aria-label="Remove pending comment"
                    :disabled="removing"
                    @click="remove"
                >
                    <Loader2 v-if="removing" class="animate-spin" />
                    <Trash2 v-else />
                </Button>
            </div>
        </div>

        <form v-if="edit.body !== null" class="space-y-2 px-3 py-3" @submit.prevent="save">
            <Textarea v-model="edit.body" class="min-h-20 text-sm" aria-label="Edit pending comment" :readonly="isSending" @keydown="handleKeydown" />
            <InputError :message="errors.body" />
            <div class="flex justify-end gap-2">
                <Button type="button" variant="ghost" size="sm" class="h-8" :disabled="isSending" @click="reset">Cancel</Button>
                <Button type="submit" size="sm" class="h-8" :disabled="isSending || isBlank">
                    <Loader2 v-if="isSending" class="animate-spin" />
                    Save
                </Button>
            </div>
        </form>
        <MarkdownText v-else :text="comment.body" class="px-3 py-3" />
    </div>
</template>
