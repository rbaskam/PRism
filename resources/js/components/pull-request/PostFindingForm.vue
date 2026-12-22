<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { DialogFooter } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { isLocking, useDraft } from '@/composables/useDraft';
import type { ReviewFinding } from '@/types';
import { Loader2, MapPin, Send } from 'lucide-vue-next';
import { onBeforeUnmount } from 'vue';
import FindingTitle from './FindingTitle.vue';
import { usePageView } from './page-view';
import SeverityBadge from './SeverityBadge.vue';
import { findingLocation, refreshConversation } from './utils';

/**
 * The comment an AI finding is posted as. It starts as Claude's text each time the dialog opens. What the user changed
 * is only kept while it's being posted, in case GitHub refuses it, and behind the lock screen.
 */
const props = defineProps<{
    pullRequestId: number;
    finding: ReviewFinding;
}>();

const view = usePageView(props.pullRequestId);

const {
    draft: comment,
    isSending,
    errors,
    problem,
    send,
    reset,
} = useDraft(`finding:${props.finding.id}:comment`, () => ({
    body: props.finding.comment_body,
}));

const location = findingLocation(props.finding);
const canPlaceInline = props.finding.path !== null && props.finding.line !== null;

onBeforeUnmount(() => {
    if (!isSending.value && !isLocking()) {
        reset();
    }
});

/** While this finding is being posted, the user may close the dialog and open it for another one. */
function isOpen(): boolean {
    return view.dialog === 'post-finding' && view.findingId === props.finding.id;
}

function close(): void {
    if (isOpen()) {
        view.dialog = null;
    }
}

async function submit(): Promise<void> {
    if (comment.body.trim() === '') {
        return;
    }

    if (await send('POST', route('findings.post', { finding: props.finding.id }), { body: comment.body }, isOpen)) {
        reset();
        close();
        refreshConversation(props.pullRequestId);
    }
}

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        submit();
    }
}
</script>

<template>
    <form class="grid gap-3" @submit.prevent="submit">
        <div class="flex items-start gap-2 text-sm">
            <SeverityBadge :severity="finding.severity" />
            <FindingTitle :title="finding.title" class="min-w-0 leading-5 font-medium" />
        </div>

        <p class="flex items-start gap-2 rounded-md bg-muted/60 px-3 py-2 text-xs text-muted-foreground">
            <MapPin class="mt-px size-3.5 shrink-0" />
            <span v-if="canPlaceInline" class="min-w-0">
                Placed on
                <code class="rounded bg-background px-1 py-0.5 font-mono break-all text-foreground">{{ location }}</code>
                in the diff when that line is part of the change. Otherwise it's added as a pull request comment that mentions the file and line.
            </span>
            <span v-else-if="location" class="min-w-0">
                Added as a pull request comment that mentions
                <code class="rounded bg-background px-1 py-0.5 font-mono break-all text-foreground">{{ location }}</code>.
            </span>
            <span v-else>Added as a pull request comment, since this finding isn't tied to a line.</span>
        </p>

        <div class="grid gap-1.5">
            <Textarea
                v-model="comment.body"
                class="min-h-56 font-mono text-xs leading-relaxed"
                aria-label="Comment"
                autofocus
                :readonly="isSending"
                @keydown="handleKeydown"
            />
            <InputError :message="errors.body" />
            <p class="text-xs text-muted-foreground">Markdown is supported. Press ⌘/Ctrl + Enter to post.</p>
        </div>

        <DialogFooter pinned class="gap-2" :problem="problem">
            <Button type="button" variant="outline" @click="close">Cancel</Button>
            <Button type="submit" :disabled="isSending || comment.body.trim() === ''">
                <Loader2 v-if="isSending" class="animate-spin" />
                <Send v-else />
                Post comment
            </Button>
        </DialogFooter>
    </form>
</template>
