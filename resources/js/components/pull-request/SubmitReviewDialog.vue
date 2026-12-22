<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useDraft } from '@/composables/useDraft';
import { useMemeReactions } from '@/composables/useMemeReactions';
import { useToasts } from '@/composables/useToasts';
import { sendChange } from '@/lib/changes';
import { cn } from '@/lib/utils';
import type { PendingReviewComment, PullRequest, PullRequestPermissions, ReviewFinding, SubmitReviewEvent } from '@/types';
import { Check, Loader2, MessageSquare, Trash2, XCircle } from 'lucide-vue-next';
import { computed, ref, watch, type Component } from 'vue';
import { formatLineRange } from './diff';
import EarlierCommitBadge from './EarlierCommitBadge.vue';
import FilePath from './FilePath.vue';
import FindingTitle from './FindingTitle.vue';
import { useDialog } from './page-view';
import SettingsHint from './SettingsHint.vue';
import SeverityBadge from './SeverityBadge.vue';
import { isOnEarlierCommit, isOpenFinding, refreshConversation } from './utils';

/**
 * Approve, request changes or comment on the pull request, optionally attaching AI findings as inline comments.
 */
const props = defineProps<{
    pullRequest: PullRequest;
    findings: ReviewFinding[];
    /** Comments on lines added to the review, posted with it. */
    pendingComments: PendingReviewComment[];
    permissions: PullRequestPermissions;
    initialEvent: SubmitReviewEvent;
    /** The commit the user is looking at, which the review is recorded against. */
    headSha: string | null;
}>();

const open = useDialog(props.pullRequest.id, 'review');

const { celebrate } = useMemeReactions();
const { showToast } = useToasts();

interface EventOption {
    value: SubmitReviewEvent;
    label: string;
    description: string;
    icon: Component;
    selectedClass: string;
    iconClass: string;
    submitClass: string;
}

const eventOptions: EventOption[] = [
    {
        value: 'APPROVE',
        label: 'Approve',
        description: 'Good to merge.',
        icon: Check,
        selectedClass: 'border-emerald-500 bg-emerald-50 ring-1 ring-emerald-500 dark:bg-emerald-500/10',
        iconClass: 'text-emerald-600 dark:text-emerald-400',
        submitClass: 'bg-emerald-600 text-white hover:bg-emerald-700 dark:bg-emerald-600 dark:text-white dark:hover:bg-emerald-500',
    },
    {
        value: 'REQUEST_CHANGES',
        label: 'Request changes',
        description: 'Must be fixed before merging.',
        icon: XCircle,
        selectedClass: 'border-red-500 bg-red-50 ring-1 ring-red-500 dark:bg-red-500/10',
        iconClass: 'text-red-600 dark:text-red-400',
        submitClass: 'bg-red-600 text-white hover:bg-red-700 dark:bg-red-600 dark:text-white dark:hover:bg-red-500',
    },
    {
        value: 'COMMENT',
        label: 'Comment',
        description: 'Feedback without a verdict.',
        icon: MessageSquare,
        selectedClass: 'border-primary bg-primary/5 ring-1 ring-primary',
        iconClass: 'text-foreground',
        submitClass: '',
    },
];

/** The review so far, which stays until it's submitted: the user may close the dialog to look something up. */
const {
    draft: review,
    isSending,
    errors,
    problem,
    clearErrors,
    send,
    reset,
} = useDraft(`pull-request:${props.pullRequest.id}:review`, () => ({
    event: 'COMMENT' as SubmitReviewEvent,
    body: '',
    findingIds: [] as number[],
}));

/** Findings that can still be attached: not posted before, not fixed since and not dismissed by the user. */
const attachableFindings = computed(() => props.findings.filter((finding) => !finding.is_posted && isOpenFinding(finding)));

const hasFindingsFromEarlierCommits = computed(() => attachableFindings.value.some(isFromEarlierCommit));

function isFromEarlierCommit(finding: ReviewFinding): boolean {
    return finding.path !== null && isOnEarlierCommit(finding, props.headSha);
}

/** A finding can be posted, dismissed or fixed while the dialog is open; it's no longer attached then. */
const selectedFindingIds = computed(() => review.findingIds.filter((id) => attachableFindings.value.some((finding) => finding.id === id)));

const selectedOption = computed(() => eventOptions.find((option) => option.value === review.event) ?? eventOptions[2]);

const isBodyRequired = computed(
    () =>
        review.event === 'REQUEST_CHANGES' ||
        (review.event === 'COMMENT' && selectedFindingIds.value.length === 0 && props.pendingComments.length === 0),
);

/** The pending comment being taken out of the review. */
const removingId = ref<number | null>(null);

const canSubmit = computed(() => !isSending.value && removingId.value === null && (!isBodyRequired.value || review.body.trim() !== ''));

const bodyPlaceholder = computed(() => {
    switch (review.event) {
        case 'APPROVE':
            return 'Optional message';
        case 'REQUEST_CHANGES':
            return 'What needs to change before this can merge?';
        default:
            return selectedFindingIds.value.length > 0 || props.pendingComments.length > 0 ? 'Optional summary for your comments' : 'Leave a comment';
    }
});

function isEventDisabled(event: SubmitReviewEvent): boolean {
    return event !== 'COMMENT' && !props.permissions.can_approve;
}

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    review.event = isEventDisabled(props.initialEvent) ? 'COMMENT' : props.initialEvent;
    review.findingIds = selectedFindingIds.value;
    clearErrors();
});

function toggleFinding(id: number, checked: boolean): void {
    review.findingIds = checked ? [...review.findingIds, id] : review.findingIds.filter((selectedId) => selectedId !== id);
}

function selectAllFindings(select: boolean): void {
    review.findingIds = select ? attachableFindings.value.map((finding) => finding.id) : [];
}

async function removePendingComment(comment: PendingReviewComment): Promise<void> {
    removingId.value = comment.id;
    clearErrors();
    await sendChange('DELETE', route('pending-comments.destroy', { pendingComment: comment.id }), {}, (message) => {
        if (open.value) {
            problem.value = message;
        } else {
            showToast('error', message);
        }
    });
    removingId.value = null;
}

async function submit(): Promise<void> {
    if (!canSubmit.value) {
        return;
    }

    const event = review.event;
    const accepted = await send(
        'POST',
        route('pull-requests.reviews.store', { pullRequest: props.pullRequest.id }),
        {
            event,
            body: review.body.trim() === '' ? null : review.body,
            head_sha: props.headSha,
            ...(props.permissions.can_post_findings && selectedFindingIds.value.length > 0 ? { finding_ids: selectedFindingIds.value } : {}),
        },
        () => open.value,
    );

    if (accepted) {
        celebrate(event);
        reset();
        open.value = false;
        refreshConversation(props.pullRequest.id);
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
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] max-w-2xl overflow-y-auto">
            <DialogHeader>
                <DialogTitle>Submit your review</DialogTitle>
                <DialogDescription>
                    Posted to GitHub as your review of {{ pullRequest.repository?.full_name }}#{{ pullRequest.number }}.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <div role="radiogroup" aria-label="Review type" class="grid gap-2 sm:grid-cols-3">
                        <button
                            v-for="option in eventOptions"
                            :key="option.value"
                            type="button"
                            role="radio"
                            :aria-checked="review.event === option.value"
                            :disabled="isSending || isEventDisabled(option.value)"
                            :class="
                                cn(
                                    'flex flex-col items-start gap-1 rounded-lg border p-3 text-left transition-colors hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-transparent',
                                    review.event === option.value && option.selectedClass,
                                )
                            "
                            @click="review.event = option.value"
                        >
                            <span class="flex items-center gap-1.5 text-sm font-medium">
                                <component :is="option.icon" :class="cn('size-4', option.iconClass)" />
                                {{ option.label }}
                            </span>
                            <span class="text-xs text-muted-foreground">{{ option.description }}</span>
                        </button>
                    </div>
                    <p v-if="!permissions.can_approve" class="text-xs text-muted-foreground">
                        This is your own pull request, so GitHub only lets you comment on it.
                    </p>
                    <InputError :message="errors.event" />
                </div>

                <div class="grid gap-1.5">
                    <Label for="review-body">
                        Message
                        <span v-if="isBodyRequired" class="font-normal text-muted-foreground">(required)</span>
                        <span v-else class="font-normal text-muted-foreground">(optional)</span>
                    </Label>
                    <Textarea
                        id="review-body"
                        v-model="review.body"
                        :placeholder="bodyPlaceholder"
                        class="min-h-28"
                        :readonly="isSending"
                        @keydown="handleKeydown"
                    />
                    <InputError :message="errors.body" />
                </div>

                <div v-if="pendingComments.length > 0" class="grid gap-2">
                    <p class="text-sm font-medium">
                        Your comments
                        <span class="font-normal text-muted-foreground">({{ pendingComments.length }}, posted with this review)</span>
                    </p>
                    <ul class="max-h-40 divide-y overflow-y-auto rounded-md border">
                        <li v-for="comment in pendingComments" :key="comment.id" class="flex items-start gap-2 py-2 pr-2 pl-3">
                            <span class="grid min-w-0 flex-1 grid-cols-1 gap-0.5">
                                <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                    <span class="flex min-w-0 gap-1.5 text-xs text-muted-foreground">
                                        <FilePath :path="comment.path" />
                                        <span class="shrink-0">· {{ formatLineRange(comment.start_line ?? comment.line, comment.line) }}</span>
                                    </span>
                                    <EarlierCommitBadge v-if="isOnEarlierCommit(comment, headSha)" />
                                </span>
                                <span class="line-clamp-2 text-sm wrap-anywhere">{{ comment.body }}</span>
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-7 shrink-0 text-muted-foreground hover:text-red-600 dark:hover:text-red-400 [&_svg]:size-3.5"
                                title="Remove from review"
                                aria-label="Remove pending comment"
                                :disabled="isSending || removingId !== null"
                                @click="removePendingComment(comment)"
                            >
                                <Loader2 v-if="removingId === comment.id" class="animate-spin" />
                                <Trash2 v-else />
                            </Button>
                        </li>
                    </ul>
                </div>

                <div v-if="attachableFindings.length > 0" class="grid gap-2">
                    <template v-if="permissions.can_post_findings">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-sm font-medium">
                                Attach AI findings
                                <span class="font-normal text-muted-foreground"
                                    >({{ selectedFindingIds.length }} of {{ attachableFindings.length }})</span
                                >
                            </p>
                            <div class="flex items-center gap-2 text-xs">
                                <button
                                    type="button"
                                    class="text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                                    @click="selectAllFindings(true)"
                                >
                                    Select all
                                </button>
                                <button
                                    type="button"
                                    class="text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                                    @click="selectAllFindings(false)"
                                >
                                    None
                                </button>
                            </div>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Findings with a file and line become inline comments on the diff; the rest are added to the review message.
                            <template v-if="hasFindingsFromEarlierCommits">
                                The ones found on an earlier commit are posted on that commit, so they stay with the code they're about.
                            </template>
                        </p>
                        <ul class="max-h-56 divide-y overflow-y-auto rounded-md border">
                            <li v-for="finding in attachableFindings" :key="finding.id">
                                <label class="flex cursor-pointer items-start gap-2.5 px-3 py-2 hover:bg-muted/50">
                                    <Checkbox
                                        class="mt-0.5 size-4"
                                        :checked="review.findingIds.includes(finding.id)"
                                        :disabled="isSending"
                                        @update:checked="(checked: boolean) => toggleFinding(finding.id, checked)"
                                    />
                                    <span class="grid min-w-0 flex-1 grid-cols-1 gap-0.5">
                                        <span class="flex items-start gap-2">
                                            <SeverityBadge :severity="finding.severity" />
                                            <FindingTitle :title="finding.title" class="min-w-0 text-sm leading-5" />
                                        </span>
                                        <span v-if="finding.path" class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                            <FilePath :path="finding.path" :line="finding.line" class="text-xs text-muted-foreground" />
                                            <EarlierCommitBadge v-if="isFromEarlierCommit(finding)" label="found on an earlier commit" />
                                        </span>
                                    </span>
                                </label>
                            </li>
                        </ul>
                        <InputError :message="errors.finding_ids" />
                    </template>
                    <SettingsHint v-else message="Attaching AI findings is off" />
                </div>

                <DialogFooter pinned class="gap-2" :problem="problem">
                    <Button type="button" variant="outline" @click="open = false">Cancel</Button>
                    <Button type="submit" :disabled="!canSubmit" :class="selectedOption.submitClass">
                        <Loader2 v-if="isSending" class="animate-spin" />
                        <component :is="selectedOption.icon" v-else />
                        {{ selectedOption.value === 'COMMENT' ? 'Submit comment' : selectedOption.label }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
