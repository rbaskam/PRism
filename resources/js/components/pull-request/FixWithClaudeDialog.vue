<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useDraft } from '@/composables/useDraft';
import { useMemeReactions } from '@/composables/useMemeReactions';
import { cn } from '@/lib/utils';
import type { CodeChangeTarget, PullRequest, PullRequestConversation, PullRequestPermissions, ReviewFinding, ReviewThread } from '@/types';
import { GitBranch, GitPullRequestArrow, Info, Loader2, ShieldCheck, Wand2 } from 'lucide-vue-next';
import { computed, watch } from 'vue';
import FilePath from './FilePath.vue';
import FindingTitle from './FindingTitle.vue';
import { useDialog, usePageView } from './page-view';
import SeverityBadge from './SeverityBadge.vue';
import { excerpt, type CodeChangeDraft } from './utils';

type Target = CodeChangeTarget;

const TARGETS: Target[] = ['pull_request_branch', 'new_pull_request'];

/** The backend accepts at most this many review comments, each up to this long. */
const MAX_COMMENTS = 50;
const MAX_COMMENT_LENGTH = 20000;

/**
 * "Fix with Claude": choose what Claude should change (instructions, findings, review threads) and where the
 * result should go. Claude works in a separate worktree and nothing is pushed until the user approves the diff.
 */
const props = defineProps<{
    pullRequest: PullRequest;
    findings: ReviewFinding[];
    /** Undefined while the conversation is still loading. */
    conversation: PullRequestConversation | undefined;
    permissions: PullRequestPermissions;
    /** What to start with, e.g. a finding to fix. */
    start: CodeChangeDraft;
}>();

const view = usePageView(props.pullRequest.id);
const open = useDialog(props.pullRequest.id, 'fix');

const { celebrate } = useMemeReactions();

/** Why changes can't go to a target (e.g. a fork that doesn't allow maintainer edits), or null when they can. */
function refusal(target: Target): string | null {
    return props.pullRequest.code_change_refusals?.[target] ?? null;
}

const allowedTargets = computed(() => TARGETS.filter((target) => refusal(target) === null));

/** The pull request's own branch for the author, a new pull request for others, or whichever is allowed. */
const defaultTarget = computed<Target>(() => {
    const preferred: Target = props.pullRequest.is_authored_by_me ? 'pull_request_branch' : 'new_pull_request';

    return refusal(preferred) === null ? preferred : (allowedTargets.value[0] ?? preferred);
});

/** What to change, which stays until Claude starts on it: the user may close the dialog to look something up. */
const {
    draft: fix,
    isSending,
    errors,
    problem,
    clearErrors,
    send,
    reset,
} = useDraft(`pull-request:${props.pullRequest.id}:fix`, () => ({
    /** Null until the user chooses. */
    target: null as Target | null,
    instructions: '',
    findingIds: [] as number[],
    threadIds: [] as string[],
}));

const chosenTarget = computed<Target>(() => (fix.target !== null && refusal(fix.target) === null ? fix.target : defaultTarget.value));

function chooseTarget(target: Target): void {
    if (refusal(target) === null && !isSending.value) {
        fix.target = target;
    }
}

/** Findings worth fixing: still present and not dismissed as not useful. */
const openFindings = computed(() => props.findings.filter((finding) => !finding.is_resolved && finding.status !== 'not_useful'));
const unresolvedThreads = computed(() => props.conversation?.threads.filter((thread) => !thread.is_resolved) ?? []);

const selectedComments = computed(() =>
    unresolvedThreads.value
        .filter((thread) => fix.threadIds.includes(thread.id))
        .flatMap((thread) =>
            thread.comments
                .filter((comment) => comment.body.trim() !== '')
                .map((comment) => ({
                    author: comment.author_login,
                    body: comment.body.slice(0, MAX_COMMENT_LENGTH),
                    path: thread.path,
                    line: thread.line,
                })),
        ),
);

const isInstructionsRequired = computed(() => fix.findingIds.length === 0 && selectedComments.value.length === 0);
const canSubmit = computed(
    () => !isSending.value && refusal(chosenTarget.value) === null && (!isInstructionsRequired.value || fix.instructions.trim() !== ''),
);
const otherError = computed(() => Object.entries(errors.value).find(([field]) => field !== 'instructions' && field !== 'target')?.[1]);

/** Whether the attempt being tried again was given one of the thread's comments. */
function isInStart(thread: ReviewThread): boolean {
    return thread.comments.some((comment) =>
        props.start.comments?.some(
            (chosen) =>
                chosen.author === comment.author_login && chosen.path === thread.path && chosen.body === comment.body.slice(0, MAX_COMMENT_LENGTH),
        ),
    );
}

/** Start with what the dialog was opened for (a finding, a retry); without that, keep what was typed last time. */
watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const { instructions, findingIds, comments, target } = props.start;

    if (Boolean(instructions) || (findingIds?.length ?? 0) > 0 || (comments?.length ?? 0) > 0) {
        fix.instructions = instructions ?? '';
        fix.findingIds = findingIds ?? [];
        fix.threadIds = unresolvedThreads.value.filter(isInStart).map((thread) => thread.id);
        fix.target = target ?? null;
    }

    // Some may have been fixed or resolved since they were chosen.
    fix.findingIds = fix.findingIds.filter((id) => openFindings.value.some((finding) => finding.id === id));
    fix.threadIds = fix.threadIds.filter((id) => unresolvedThreads.value.some((thread) => thread.id === id));
    clearErrors();
});

function toggleFinding(id: number, checked: boolean): void {
    fix.findingIds = checked ? [...fix.findingIds, id] : fix.findingIds.filter((selectedId) => selectedId !== id);
}

function toggleThread(id: string, checked: boolean): void {
    fix.threadIds = checked ? [...fix.threadIds, id] : fix.threadIds.filter((selectedId) => selectedId !== id);
}

async function submit(): Promise<void> {
    if (!canSubmit.value) {
        return;
    }

    const sent = JSON.stringify(fix);
    const accepted = await send(
        'POST',
        route('pull-requests.code-changes.store', { pullRequest: props.pullRequest.id }),
        {
            target: chosenTarget.value,
            instructions: fix.instructions.trim() === '' ? null : fix.instructions,
            ...(fix.findingIds.length > 0 ? { finding_ids: fix.findingIds } : {}),
            ...(selectedComments.value.length > 0 ? { comments: selectedComments.value.slice(0, MAX_COMMENTS) } : {}),
        },
        () => open.value,
    );

    if (accepted) {
        celebrate('FIX_WITH_CLAUDE');

        // While it was being sent, the user may have opened the dialog for something else.
        if (JSON.stringify(fix) === sent) {
            reset();
            open.value = false;
            view.tab = 'changes';
        }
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
                <DialogTitle class="flex items-center gap-2">
                    <Wand2 class="size-5 text-violet-500" />
                    Fix with Claude
                </DialogTitle>
                <DialogDescription>Tell Claude what to change. You'll review the diff before anything leaves your computer.</DialogDescription>
            </DialogHeader>

            <form class="grid gap-5" @submit.prevent="submit">
                <div class="grid gap-1.5">
                    <Label for="fix-instructions">
                        Instructions
                        <span class="font-normal text-muted-foreground">{{ isInstructionsRequired ? '(required)' : '(optional)' }}</span>
                    </Label>
                    <Textarea
                        id="fix-instructions"
                        v-model="fix.instructions"
                        placeholder="e.g. Rename the helper and add a test"
                        class="min-h-24"
                        :readonly="isSending"
                        @keydown="handleKeydown"
                    />
                    <InputError :message="errors.instructions" />
                </div>

                <div v-if="openFindings.length > 0" class="grid gap-2">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-medium">
                            AI findings to fix
                            <span class="font-normal text-muted-foreground">({{ fix.findingIds.length }} of {{ openFindings.length }})</span>
                        </p>
                        <div class="flex items-center gap-2 text-xs">
                            <button
                                type="button"
                                class="text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                                :disabled="isSending"
                                @click="fix.findingIds = openFindings.map((finding) => finding.id)"
                            >
                                Select all
                            </button>
                            <button
                                type="button"
                                class="text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                                :disabled="isSending"
                                @click="fix.findingIds = []"
                            >
                                None
                            </button>
                        </div>
                    </div>
                    <ul class="max-h-52 divide-y overflow-y-auto rounded-md border">
                        <li v-for="finding in openFindings" :key="finding.id">
                            <label class="flex cursor-pointer items-start gap-2.5 px-3 py-2 hover:bg-muted/50">
                                <Checkbox
                                    class="mt-0.5 size-4"
                                    :checked="fix.findingIds.includes(finding.id)"
                                    :disabled="isSending"
                                    @update:checked="(checked: boolean) => toggleFinding(finding.id, checked)"
                                />
                                <span class="grid min-w-0 flex-1 gap-0.5">
                                    <span class="flex items-start gap-2">
                                        <SeverityBadge :severity="finding.severity" />
                                        <FindingTitle :title="finding.title" class="min-w-0 text-sm leading-5" />
                                    </span>
                                    <FilePath v-if="finding.path" :path="finding.path" :line="finding.line" class="text-xs text-muted-foreground" />
                                </span>
                            </label>
                        </li>
                    </ul>
                </div>

                <div class="grid gap-2">
                    <p class="text-sm font-medium">
                        Review threads to address
                        <span v-if="conversation" class="font-normal text-muted-foreground">
                            ({{ fix.threadIds.length }} of {{ unresolvedThreads.length }})
                        </span>
                    </p>
                    <p v-if="!conversation" class="flex items-center gap-2 text-xs text-muted-foreground">
                        <Loader2 class="size-3.5 animate-spin" />
                        Loading the conversation from GitHub…
                    </p>
                    <p v-else-if="unresolvedThreads.length === 0" class="text-xs text-muted-foreground">There are no unresolved review threads.</p>
                    <ul v-else class="max-h-52 divide-y overflow-y-auto rounded-md border">
                        <li v-for="thread in unresolvedThreads" :key="thread.id">
                            <label class="flex cursor-pointer items-start gap-2.5 px-3 py-2 hover:bg-muted/50">
                                <Checkbox
                                    class="mt-0.5 size-4"
                                    :checked="fix.threadIds.includes(thread.id)"
                                    :disabled="isSending"
                                    @update:checked="(checked: boolean) => toggleThread(thread.id, checked)"
                                />
                                <span class="grid min-w-0 flex-1 gap-0.5">
                                    <FilePath :path="thread.path" :line="thread.line" class="text-xs text-muted-foreground" />
                                    <span v-if="thread.comments[0]" class="line-clamp-2 text-sm leading-5 wrap-anywhere">
                                        <span class="font-medium">{{ thread.comments[0].author_login }}:</span>
                                        {{ excerpt(thread.comments[0].body) }}
                                    </span>
                                    <span v-if="thread.comments.length > 1" class="text-xs text-muted-foreground">
                                        +{{ thread.comments.length - 1 }} more comment{{ thread.comments.length === 2 ? '' : 's' }}
                                    </span>
                                </span>
                            </label>
                        </li>
                    </ul>
                    <p v-if="selectedComments.length > MAX_COMMENTS" class="text-xs text-amber-700 dark:text-amber-400">
                        Only the first {{ MAX_COMMENTS }} comments are sent to Claude.
                    </p>
                </div>

                <div class="grid gap-2">
                    <p class="text-sm font-medium">Where should the changes go?</p>
                    <div role="radiogroup" aria-label="Where the changes go" class="grid gap-2 sm:grid-cols-2">
                        <button
                            v-for="target in TARGETS"
                            :key="target"
                            type="button"
                            role="radio"
                            :aria-checked="chosenTarget === target"
                            :aria-disabled="refusal(target) !== null || isSending"
                            :aria-describedby="`fix-target-${target}-description`"
                            :data-target="target"
                            :class="
                                cn(
                                    'flex flex-col items-start gap-1 rounded-lg border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden',
                                    refusal(target) === null ? 'hover:bg-muted/60' : 'cursor-not-allowed bg-muted/40',
                                    chosenTarget === target && refusal(target) === null && 'border-primary bg-primary/5 ring-1 ring-primary',
                                )
                            "
                            @click="chooseTarget(target)"
                        >
                            <span :class="cn('flex items-center gap-1.5 text-sm font-medium', refusal(target) !== null && 'text-muted-foreground')">
                                <component
                                    :is="target === 'pull_request_branch' ? GitBranch : GitPullRequestArrow"
                                    :class="cn('size-4', refusal(target) === null ? 'text-violet-500' : 'text-muted-foreground')"
                                />
                                {{ target === 'pull_request_branch' ? "Commit to this pull request's branch" : 'Open a new pull request' }}
                            </span>
                            <span
                                v-if="refusal(target) !== null"
                                :id="`fix-target-${target}-description`"
                                class="flex items-start gap-1 text-xs text-muted-foreground"
                            >
                                <Info class="mt-px size-3.5 shrink-0" />
                                <span>{{ refusal(target) }}</span>
                            </span>
                            <span
                                v-else-if="target === 'pull_request_branch'"
                                :id="`fix-target-${target}-description`"
                                class="text-xs text-muted-foreground"
                            >
                                Adds commits to
                                <code class="rounded bg-muted px-1 font-mono break-all"
                                    >{{ pullRequest.is_cross_repository ? `${pullRequest.head_repository}:` : '' }}{{ pullRequest.head_ref }}</code
                                >.
                            </span>
                            <span v-else :id="`fix-target-${target}-description`" class="text-xs text-muted-foreground">
                                Into <code class="rounded bg-muted px-1 font-mono break-all">{{ pullRequest.head_ref }}</code>, so the author can
                                review it.
                            </span>
                        </button>
                    </div>
                    <p v-if="allowedTargets.length === 0" class="text-xs text-muted-foreground" role="note">
                        Claude can't make changes for this pull request: there's nowhere PRism may push them.
                    </p>
                    <InputError :message="errors.target" />
                </div>

                <p class="flex items-start gap-2 rounded-md bg-muted/60 px-3 py-2 text-xs text-muted-foreground">
                    <ShieldCheck class="mt-px size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <span>
                        Nothing is pushed until you've reviewed and approved the diff. Claude works in a separate git worktree of your local checkout,
                        so your own checkout and branch are untouched.
                    </span>
                </p>

                <DialogFooter pinned class="gap-2" :problem="problem ?? otherError">
                    <Button type="button" variant="outline" @click="open = false">Cancel</Button>
                    <Button type="submit" :disabled="!canSubmit">
                        <Loader2 v-if="isSending" class="animate-spin" />
                        <Wand2 v-else />
                        Start fixing
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
