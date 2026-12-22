<script setup lang="ts">
import ExternalLink from '@/components/ExternalLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDuration, timeAgo } from '@/lib/pull-requests';
import type { CodeChange, PullRequestPermissions } from '@/types';
import { router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    ExternalLink as ExternalLinkIcon,
    GitBranch,
    GitCommitHorizontal,
    GitPullRequestArrow,
    Ban,
    Info,
    Loader2,
    RotateCcw,
    Trash2,
    Upload,
    Wand2,
    X,
    XCircle,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import CodeChangeDiff from './CodeChangeDiff.vue';
import ElapsedTime from './ElapsedTime.vue';
import MarkdownText from './MarkdownText.vue';
import SettingsHint from './SettingsHint.vue';
import { codeChangeStatusStyles, formatCost, formatDateTime, pageVisit, shortSha } from './utils';

/**
 * One "Fix with Claude" attempt: progress while Claude works, then the summary, commits and diff to review,
 * with Push, Discard and Try again.
 */
const props = defineProps<{
    change: CodeChange;
    headRef: string | null;
    permissions: PullRequestPermissions;
}>();

const emit = defineEmits<{
    retry: [change: CodeChange];
}>();

const cancelling = ref(false);
const pushing = ref(false);
const discarding = ref(false);
const confirmingDiscard = ref(false);

const isNewPullRequest = computed(() => props.change.target === 'new_pull_request');
const status = computed(() => codeChangeStatusStyles[props.change.status]);
/** The branch the changes go to, with the fork's name when they go onto a fork's branch. */
const destination = computed(() =>
    props.change.pushes_to_fork ? `${props.change.destination_repository}:${props.change.destination_branch}` : props.change.destination_branch,
);
const pushLabel = computed(() => (isNewPullRequest.value ? 'Push and open pull request' : `Push to ${destination.value}`));

function push(): void {
    router.post(
        route('code-changes.push', { codeChange: props.change.id }),
        {},
        pageVisit({
            onStart: () => (pushing.value = true),
            onFinish: () => (pushing.value = false),
        }),
    );
}

function cancel(): void {
    router.post(
        route('code-changes.cancel', { codeChange: props.change.id }),
        {},
        pageVisit({
            onStart: () => (cancelling.value = true),
            onFinish: () => (cancelling.value = false),
        }),
    );
}

function discard(): void {
    router.delete(
        route('code-changes.destroy', { codeChange: props.change.id }),
        pageVisit({
            onStart: () => (discarding.value = true),
            onFinish: () => {
                discarding.value = false;
                confirmingDiscard.value = false;
            },
        }),
    );
}
</script>

<template>
    <article class="overflow-clip rounded-lg border bg-card text-card-foreground">
        <header class="flex flex-wrap items-center gap-2 border-b px-4 py-2.5">
            <Wand2 class="size-4 text-violet-500" />
            <h3 class="text-sm font-medium">Fix with Claude</h3>
            <Badge :variant="status.badge">
                <Loader2 v-if="change.is_active" class="animate-spin" />
                {{ status.label }}
            </Badge>
            <span class="flex min-w-0 items-start gap-1 text-xs text-muted-foreground">
                <component :is="isNewPullRequest ? GitPullRequestArrow : GitBranch" class="mt-px size-3.5 shrink-0" />
                <span v-if="isNewPullRequest" class="min-w-0 wrap-anywhere">
                    new pull request into <code class="font-mono text-foreground">{{ headRef }}</code>
                </span>
                <span v-else class="min-w-0 wrap-anywhere">
                    commits on <code class="font-mono text-foreground">{{ destination }}</code>
                </span>
            </span>
            <span class="ml-auto text-xs text-muted-foreground" :title="formatDateTime(change.created_at)">{{ timeAgo(change.created_at) }}</span>
        </header>

        <div class="space-y-4 px-4 py-3">
            <div v-if="change.instructions || change.finding_ids.length" class="space-y-1 text-sm">
                <p v-if="change.instructions" class="border-l-2 pl-3 wrap-anywhere whitespace-pre-wrap text-muted-foreground">
                    {{ change.instructions }}
                </p>
                <p v-if="change.finding_ids.length" class="text-xs text-muted-foreground">
                    Fixing {{ change.finding_ids.length }} AI finding{{ change.finding_ids.length === 1 ? '' : 's' }}
                </p>
            </div>

            <div
                v-if="change.status === 'queued' || change.status === 'running'"
                class="flex items-center gap-3 rounded-lg border border-violet-300 bg-violet-50 px-4 py-3 text-sm text-violet-950 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-100"
                role="status"
                aria-live="polite"
            >
                <Loader2 class="size-4 shrink-0 animate-spin text-violet-500" />
                <span class="font-medium">Claude is changing the code… (<ElapsedTime :since="change.started_at ?? change.created_at" />)</span>
                <span class="ml-auto hidden text-xs opacity-75 xl:inline">
                    {{
                        change.status === 'queued'
                            ? 'Waiting for the worker to pick it up.'
                            : 'Working in a separate worktree. Nothing is pushed yet.'
                    }}
                </span>
                <Button
                    size="sm"
                    variant="outline"
                    class="ml-auto shrink-0 border-violet-300 bg-transparent hover:bg-violet-100 xl:ml-0 dark:border-violet-500/40 dark:hover:bg-violet-500/20"
                    :disabled="cancelling"
                    @click="cancel"
                >
                    <Loader2 v-if="cancelling" class="animate-spin" />
                    <X v-else />
                    Stop Claude
                </Button>
            </div>

            <div
                v-else-if="change.status === 'pushing'"
                class="flex items-center gap-3 rounded-lg border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-950 dark:border-sky-500/30 dark:bg-sky-500/10 dark:text-sky-100"
                role="status"
                aria-live="polite"
            >
                <Loader2 class="size-4 shrink-0 animate-spin text-sky-500" />
                <span class="min-w-0 font-medium wrap-anywhere">
                    Pushing to <code class="font-mono">{{ destination }}</code>{{ isNewPullRequest ? ' and opening a pull request' : '' }}…
                </span>
            </div>

            <div
                v-else-if="change.status === 'pushed'"
                class="flex flex-wrap items-center gap-3 rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100"
                role="status"
            >
                <CheckCircle2 class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                <span class="min-w-0 font-medium wrap-anywhere">
                    Pushed to
                    <code class="font-mono">{{ change.pushes_to_fork ? destination : (change.pushed_branch ?? change.destination_branch) }}</code>
                    <span v-if="change.pushed_at" class="font-normal opacity-75" :title="formatDateTime(change.pushed_at)">
                        {{ timeAgo(change.pushed_at) }}
                    </span>
                </span>
                <Button v-if="change.created_pull_request_url" size="sm" variant="outline" class="ml-auto h-7 bg-transparent text-xs" as-child>
                    <ExternalLink :href="change.created_pull_request_url">
                        <ExternalLinkIcon />
                        Open pull request
                    </ExternalLink>
                </Button>
            </div>

            <div
                v-else-if="change.status === 'failed'"
                class="flex items-start gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200"
                role="alert"
            >
                <XCircle class="mt-0.5 size-4 shrink-0" />
                <div class="space-y-1 min-w-0 flex-1">
                    <p class="font-medium">Claude couldn't make the changes</p>
                    <p v-if="change.error" class="max-h-40 overflow-auto font-mono text-xs wrap-break-word whitespace-pre-wrap">{{ change.error }}</p>
                </div>
            </div>

            <p v-else-if="change.status === 'cancelled'" class="flex items-center gap-2 text-sm font-medium">
                <Ban class="size-4 text-muted-foreground" />
                You stopped Claude before it finished. Nothing was changed.
            </p>

            <p v-else-if="change.status === 'no_changes'" class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 text-amber-500" />
                Claude didn't change anything.
            </p>

            <div
                v-if="change.status === 'pushed' && change.error"
                class="flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100"
                role="alert"
            >
                <AlertTriangle class="mt-0.5 size-4 shrink-0" />
                <p class="min-w-0 flex-1 wrap-break-word">{{ change.error }}</p>
            </div>

            <div
                v-if="change.status === 'ready' && change.error"
                class="flex items-start gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200"
                role="alert"
            >
                <XCircle class="mt-0.5 size-4 shrink-0" />
                <div class="space-y-1 min-w-0 flex-1">
                    <p class="font-medium">The last push didn't go through. The changes are still here, so you can push again.</p>
                    <p class="max-h-40 overflow-auto font-mono text-xs wrap-break-word whitespace-pre-wrap">{{ change.error }}</p>
                </div>
            </div>

            <MarkdownText v-if="change.summary && !change.is_active" :text="change.summary" />

            <div
                v-if="change.commits.length && (change.status === 'ready' || change.status === 'pushed' || change.status === 'pushing')"
                class="space-y-1"
            >
                <p class="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                    {{ change.commits.length }} commit{{ change.commits.length === 1 ? '' : 's' }}
                </p>
                <ul class="divide-y rounded-md border text-sm">
                    <li v-for="commit in change.commits" :key="commit.sha" class="flex items-start gap-2 px-3 py-1.5">
                        <GitCommitHorizontal class="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                        <code class="mt-px shrink-0 font-mono text-xs text-muted-foreground">{{ shortSha(commit.sha) }}</code>
                        <span class="min-w-0 wrap-break-word">{{ commit.message }}</span>
                    </li>
                </ul>
            </div>

            <div
                v-if="!change.is_active && !['failed', 'cancelled'].includes(change.status)"
                class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
            >
                <span v-if="change.status !== 'no_changes'" class="font-mono tabular-nums">
                    <span class="text-emerald-600 dark:text-emerald-400">+{{ change.additions }}</span>
                    <span class="ml-1 text-red-600 dark:text-red-400">−{{ change.deletions }}</span>
                </span>
                <span v-if="change.status !== 'no_changes'">{{ change.files_changed }} file{{ change.files_changed === 1 ? '' : 's' }} changed</span>
                <span v-if="change.cost_usd != null" class="tabular-nums">{{ formatCost(change.cost_usd) }}</span>
                <span v-if="change.duration_ms != null" class="tabular-nums">{{ formatDuration(change.duration_ms) }}</span>
                <span v-if="change.model" class="font-mono">{{ change.model }}</span>
            </div>

            <div v-if="!change.is_active && change.status !== 'pushed'" class="flex flex-wrap items-center gap-2 border-t pt-3">
                <template v-if="change.status === 'ready'">
                    <Button
                        size="sm"
                        :disabled="!permissions.can_push || change.push_refusal !== null || pushing"
                        class="max-w-full bg-emerald-600 text-white hover:bg-emerald-700 dark:bg-emerald-600 dark:text-white dark:hover:bg-emerald-500"
                        :title="pushLabel"
                        @click="push"
                    >
                        <Loader2 v-if="pushing" class="animate-spin" />
                        <Upload v-else />
                        <span class="truncate">{{ pushLabel }}</span>
                    </Button>
                    <p v-if="change.push_refusal" class="flex min-w-0 basis-full items-start gap-1.5 text-xs text-muted-foreground xl:basis-auto">
                        <Info class="mt-px size-3.5 shrink-0" />
                        <span>{{ change.push_refusal }}</span>
                    </p>
                    <SettingsHint v-else-if="!permissions.can_push" message="Pushing is off" />
                </template>

                <Button size="sm" variant="outline" @click="emit('retry', change)">
                    <RotateCcw />
                    Try again
                </Button>

                <div class="ml-auto flex items-center gap-2">
                    <template v-if="confirmingDiscard">
                        <span class="text-xs text-muted-foreground">
                            {{
                                change.status === 'ready'
                                    ? 'Discard these changes? This removes the worktree and its commits.'
                                    : 'Remove this attempt?'
                            }}
                        </span>
                        <Button size="sm" variant="destructive" :disabled="discarding" @click="discard">
                            <Loader2 v-if="discarding" class="animate-spin" />
                            {{ change.status === 'ready' ? 'Discard' : 'Remove' }}
                        </Button>
                        <Button size="sm" variant="ghost" @click="confirmingDiscard = false">Keep</Button>
                    </template>
                    <Button v-else size="sm" variant="ghost" class="text-muted-foreground hover:text-red-600" @click="confirmingDiscard = true">
                        <Trash2 />
                        {{ change.status === 'ready' ? 'Discard' : 'Remove' }}
                    </Button>
                </div>
            </div>

            <CodeChangeDiff v-if="change.status === 'ready' && change.diff" :diff="change.diff" />
        </div>
    </article>
</template>
