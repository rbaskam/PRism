<script setup lang="ts">
import { Button, type ButtonVariants } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useReviewChoices } from '@/composables/useReviewChoices';
import type { RepositorySummary } from '@/types';
import { Link } from '@inertiajs/vue3';
import { Bot, Info, Loader2, Sparkles } from 'lucide-vue-next';
import { computed, ref, type HTMLAttributes } from 'vue';
import ReviewChoiceFields from './ReviewChoiceFields.vue';
import { failedWithFlash, startReviewRun } from './utils';

/**
 * "Review with AI": shows the prompt Claude will run with before queueing the review, and lets the user pick how hard
 * Claude thinks this time.
 *
 * It is the filled, main button where a review is the next thing to do: nothing has been reviewed yet, or commits
 * were pushed after the last review. Beside a review that is up to date it is passed `variant="outline"`, so it
 * doesn't compete with reading the findings and approving.
 */
const props = withDefaults(
    defineProps<{
        pullRequestId: number;
        reviewPrompt: string;
        canRunReview: boolean;
        hasRuns: boolean;
        isRunning: boolean;
        size?: 'default' | 'sm';
        variant?: ButtonVariants['variant'];
        /** Classes for the button itself, e.g. to match a coloured notice it sits in. */
        buttonClass?: HTMLAttributes['class'];
        /** The pull request's repository, to link to its own review prompt when it has one. */
        repository?: RepositorySummary;
    }>(),
    {
        size: 'sm',
        variant: 'default',
        buttonClass: undefined,
        repository: undefined,
    },
);

const open = ref(false);
const processing = ref(false);
const choices = useReviewChoices(open);

const label = computed(() => (props.hasRuns ? 'Re-run AI review' : 'Review with AI'));

/** Where the prompt shown in the dialog is edited: the repository's own prompt, or the app-wide one. */
const promptLink = computed(() =>
    props.repository?.has_custom_review_prompt
        ? { href: route('repositories.show', { repository: props.repository.id }), label: `Edit ${props.repository.full_name}'s prompt` }
        : { href: route('settings.review'), label: 'Edit in Settings → PR review' },
);

function confirm(): void {
    startReviewRun(props.pullRequestId, choices.value, {
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onSuccess: (page) => {
            if (!failedWithFlash(page)) {
                open.value = false;
            }
        },
    });
}
</script>

<template>
    <div class="contents">
        <Tooltip v-if="!canRunReview">
            <TooltipTrigger as-child>
                <span tabindex="0" class="inline-flex">
                    <Button :size="size" :variant="variant" :class="buttonClass" disabled>
                        <Sparkles />
                        {{ label }}
                    </Button>
                </span>
            </TooltipTrigger>
            <TooltipContent class="max-w-xs text-xs">
                Claude isn't connected yet.
                <Link :href="route('settings.claude')" class="font-medium underline underline-offset-2">Connect Claude in Settings</Link>
                to run AI reviews.
            </TooltipContent>
        </Tooltip>

        <Button v-else-if="isRunning" :size="size" :variant="variant" :class="buttonClass" disabled>
            <Loader2 class="animate-spin" />
            Reviewing…
        </Button>

        <Button v-else :size="size" :variant="variant" :class="buttonClass" data-run-review @click="open = true">
            <Sparkles />
            {{ label }}
        </Button>

        <Dialog v-model:open="open">
            <DialogContent class="max-h-[90vh] max-w-2xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle class="flex items-center gap-2">
                        <Bot class="size-5 text-violet-500" />
                        {{ hasRuns ? 'Re-run the AI review?' : 'Review this pull request with AI?' }}
                    </DialogTitle>
                    <DialogDescription>
                        Claude Code reviews the pull request read-only in the background. Nothing is written to GitHub until you decide to post it.
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Prompt sent to Claude</p>
                        <Link :href="promptLink.href" class="text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground">
                            {{ promptLink.label }}
                        </Link>
                    </div>
                    <pre
                        class="max-h-[clamp(6rem,90vh-29rem,18rem)] overflow-auto rounded-md border bg-muted/50 p-3 font-mono text-xs leading-relaxed wrap-anywhere whitespace-pre-wrap"
                        >{{ reviewPrompt }}</pre>
                </div>

                <ReviewChoiceFields v-model="choices" />

                <p v-if="hasRuns" class="flex items-start gap-2 rounded-md bg-sky-50 p-3 text-xs text-sky-900 dark:bg-sky-500/10 dark:text-sky-200">
                    <Info class="mt-px size-4 shrink-0" />
                    Previous findings and your decisions are sent to Claude so it re-checks them instead of repeating them.
                </p>

                <DialogFooter class="gap-2">
                    <Button variant="outline" @click="open = false">Cancel</Button>
                    <Button :disabled="processing" @click="confirm">
                        <Loader2 v-if="processing" class="animate-spin" />
                        <Sparkles v-else />
                        Start review
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
