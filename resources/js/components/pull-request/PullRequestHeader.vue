<script setup lang="ts">
import ExternalLink from '@/components/ExternalLink.vue';
import SnoozeMenu from '@/components/pull-requests/SnoozeMenu.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useClock } from '@/composables/useClock';
import { attentionStyles, checksLabel, closedStateLabel, formatSnoozedUntil, ownReviewDecision, timeAgo } from '@/lib/pull-requests';
import type { PullRequest, PullRequestPermissions, SharedData, SubmitReviewEvent } from '@/types';
import { usePage } from '@inertiajs/vue3';
import {
    AlarmClock,
    AlertTriangle,
    ArrowRight,
    Check,
    ExternalLink as ExternalLinkIcon,
    FileDiff,
    GitMerge,
    GitPullRequestClosed,
    GitPullRequestDraft,
    MessageSquare,
    XCircle,
} from 'lucide-vue-next';
import { computed } from 'vue';
import FixWithClaudeButton from './FixWithClaudeButton.vue';
import GithubAvatar from './GithubAvatar.vue';
import RunReviewButton from './RunReviewButton.vue';
import { formatDateTime, pageVisit } from './utils';

const props = defineProps<{
    pullRequest: PullRequest;
    permissions: PullRequestPermissions;
    reviewPrompt: string;
    hasRuns: boolean;
    isReviewRunning: boolean;
    /** Nothing has been reviewed yet, or commits were pushed after the last review: reviewing is the next thing to do. */
    isReviewNeeded: boolean;
    /** Claude is changing or pushing code for this pull request ("Fix with Claude"). */
    isChangingCode: boolean;
}>();

const emit = defineEmits<{
    review: [event: SubmitReviewEvent];
    fix: [];
}>();

const page = usePage<SharedData>();
/** The times in the header move on as time passes, in step with the ones in the sidebar. */
const now = useClock();

const attention = computed(() => attentionStyles[props.pullRequest.attention]);
const reviewDecision = computed(() => ownReviewDecision(props.pullRequest));
const checks = computed(() => checksLabel(props.pullRequest.checks_state));
const closedState = computed(() => closedStateLabel(props.pullRequest));
const hasConflicts = computed(() => props.pullRequest.mergeable === 'CONFLICTING');

const myReviewLabel: Record<NonNullable<PullRequest['my_review_state']>, string> = {
    APPROVED: 'approved',
    CHANGES_REQUESTED: 'requested changes',
    COMMENTED: 'commented',
    DISMISSED: 'reviewed (dismissed)',
};

const newCommitsMessage = computed(() => {
    const since = props.pullRequest.my_review_submitted_at ? ` (${timeAgo(props.pullRequest.my_review_submitted_at, now.value)})` : '';

    return `New commits were pushed since your last review${since}. Take another look before it merges.`;
});

interface RequestedReviewer {
    key: string;
    /** "@octocat" or "@acme/backend". */
    handle: string;
    title: string;
    isTeam: boolean;
    /** The request is for the user: by name, or through a team they are in. */
    isMe: boolean;
}

const requestedReviewers = computed<RequestedReviewer[]>(() => {
    const myLogin = page.props.github?.login?.toLowerCase();
    const myTeams = props.pullRequest.requested_via_teams.map((team) => team.toLowerCase());

    return props.pullRequest.requested_reviewers.map((reviewer) => {
        if (reviewer.type === 'user') {
            const handle = `@${reviewer.login}`;

            return { key: `user:${reviewer.login}`, handle, title: handle, isTeam: false, isMe: reviewer.login.toLowerCase() === myLogin };
        }

        const team = `${reviewer.organization}/${reviewer.slug}`;

        return { key: `team:${team}`, handle: `@${team}`, title: reviewer.name, isTeam: true, isMe: myTeams.includes(team.toLowerCase()) };
    });
});

/**
 * The open request for the user's own review, if there is one. The badge above the title already says the pull
 * request is waiting for them, so this adds only what the badge can't: how they were asked, and when. A request by
 * name says more than one through a team, so the teams are named only when that is the only way they were asked.
 */
const myReviewRequest = computed<{ teams: RequestedReviewer[] } | null>(() => {
    const mine = requestedReviewers.value.filter((reviewer) => reviewer.isMe);

    if (mine.length === 0) {
        return null;
    }

    return { teams: mine.some((reviewer) => !reviewer.isTeam) ? [] : mine };
});

/** " through @acme/backend 3 days ago": how the request reached the user and when, to follow "Your review was requested". */
const myReviewRequestDetails = computed(() => {
    const teams = myReviewRequest.value?.teams.map((team) => team.handle) ?? [];
    const through = teams.length > 0 ? ` through ${teams.join(' and ')}` : '';
    const since = props.pullRequest.awaiting_review_since ? ` ${timeAgo(props.pullRequest.awaiting_review_since, now.value)}` : '';

    return `${through}${since}`;
});

const otherReviewers = computed(() => requestedReviewers.value.filter((reviewer) => !reviewer.isMe));
</script>

<template>
    <header class="flex flex-col gap-3">
        <div class="flex items-start justify-between gap-6">
            <div class="space-y-2 min-w-0 grow">
                <div class="flex flex-wrap items-center gap-1.5">
                    <Badge :variant="attention.badge">
                        <span class="size-1.5 rounded-full" :class="attention.dot" />
                        {{ attention.label }}
                    </Badge>
                    <Badge v-if="reviewDecision" :variant="reviewDecision.badge" :title="reviewDecision.title">
                        <component :is="reviewDecision.icon" />
                        {{ reviewDecision.label }}
                    </Badge>
                    <Badge v-if="pullRequest.snoozed_until" variant="muted">
                        <AlarmClock />
                        Snoozed until {{ formatSnoozedUntil(pullRequest.snoozed_until) }}
                    </Badge>
                    <Badge v-if="closedState" :variant="closedState.badge">
                        <GitMerge v-if="closedState.badge === 'merged'" />
                        <GitPullRequestClosed v-else />
                        {{ closedState.label }}
                    </Badge>
                    <Badge v-if="pullRequest.is_draft" variant="muted">
                        <GitPullRequestDraft />
                        Draft
                    </Badge>
                    <Badge v-if="checks" :variant="checks.badge">{{ checks.label }}</Badge>
                    <Badge v-if="hasConflicts" variant="danger">
                        <AlertTriangle />
                        Merge conflicts
                    </Badge>
                    <span
                        v-for="label in pullRequest.labels"
                        :key="label.name"
                        class="inline-flex items-center rounded-full border px-2 py-0.5 text-[0.6875rem] leading-4 font-medium"
                        :style="{ borderColor: `#${label.color}80`, backgroundColor: `#${label.color}26` }"
                    >
                        {{ label.name }}
                    </span>
                </div>

                <h1 class="text-xl leading-snug font-semibold tracking-tight wrap-anywhere">
                    {{ pullRequest.title }}
                    <span class="font-normal text-muted-foreground">#{{ pullRequest.number }}</span>
                </h1>

                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-muted-foreground">
                    <span v-if="pullRequest.author_login" class="inline-flex items-center gap-1.5">
                        <GithubAvatar :login="pullRequest.author_login" :url="pullRequest.author_avatar_url" class="size-5 text-[0.5625rem]" />
                        <span class="font-medium text-foreground">{{ pullRequest.author_login }}</span>
                    </span>
                    <span v-if="pullRequest.head_ref" class="inline-flex min-w-0 items-center gap-1 font-mono">
                        <span class="truncate rounded bg-muted px-1.5 py-0.5 text-foreground" :title="pullRequest.head_ref">{{
                            pullRequest.head_ref
                        }}</span>
                        <ArrowRight class="size-3 shrink-0" />
                        <span class="truncate rounded bg-muted px-1.5 py-0.5 text-foreground" :title="pullRequest.base_ref ?? undefined">{{
                            pullRequest.base_ref
                        }}</span>
                    </span>
                    <span class="inline-flex items-center gap-1.5 font-mono tabular-nums">
                        <span class="text-emerald-600 dark:text-emerald-400">+{{ pullRequest.additions.toLocaleString() }}</span>
                        <span class="text-red-600 dark:text-red-400">−{{ pullRequest.deletions.toLocaleString() }}</span>
                    </span>
                    <span class="inline-flex items-center gap-1">
                        <FileDiff class="size-3.5" />
                        {{ pullRequest.changed_files }} file{{ pullRequest.changed_files === 1 ? '' : 's' }}
                    </span>
                    <span v-if="pullRequest.updated_at" :title="formatDateTime(pullRequest.updated_at)"
                        >Updated {{ timeAgo(pullRequest.updated_at, now) }}</span
                    >
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                <SnoozeMenu :pull-request="pullRequest" :visit-options="pageVisit()" />
                <Button variant="outline" size="icon" class="size-8" title="Open on GitHub" as-child>
                    <ExternalLink :href="pullRequest.html_url">
                        <ExternalLinkIcon />
                        <span class="sr-only">Open on GitHub</span>
                    </ExternalLink>
                </Button>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-t pt-3">
            <div class="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-muted-foreground" data-review-requests>
                <span
                    v-if="myReviewRequest"
                    class="text-foreground"
                    :title="pullRequest.awaiting_review_since ? formatDateTime(pullRequest.awaiting_review_since) : undefined"
                    data-review-waiting
                >
                    <span class="font-medium">Your review was requested</span>{{ myReviewRequestDetails }}
                </span>
                <template v-if="otherReviewers.length > 0">
                    <span v-if="myReviewRequest" aria-hidden="true">·</span>
                    <span>{{ myReviewRequest ? 'Also requested from' : 'Review requested from' }}</span>
                    <Badge
                        v-for="reviewer in otherReviewers"
                        :key="reviewer.key"
                        variant="outline"
                        :title="reviewer.title"
                        class="max-w-full font-mono font-normal"
                    >
                        <span class="truncate">{{ reviewer.handle }}</span>
                    </Badge>
                </template>
                <span v-if="requestedReviewers.length === 0">No pending review requests</span>
                <span v-if="pullRequest.my_review_state" class="before:mr-1.5 before:content-['·']">
                    You {{ myReviewLabel[pullRequest.my_review_state] }}
                    <span v-if="pullRequest.my_review_submitted_at" :title="formatDateTime(pullRequest.my_review_submitted_at)">
                        {{ timeAgo(pullRequest.my_review_submitted_at, now) }}
                    </span>
                </span>
            </div>

            <!-- Tight enough to stay on one line in the smallest window. -->
            <div class="flex flex-wrap items-center gap-1.5 [&_button]:px-2.5" data-pull-request-actions>
                <Tooltip :disabled="permissions.can_approve">
                    <TooltipTrigger as-child>
                        <span class="inline-flex" :tabindex="permissions.can_approve ? undefined : 0">
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="!permissions.can_approve"
                                class="border-emerald-600/40 text-emerald-700 hover:bg-emerald-50 hover:text-emerald-800 dark:border-emerald-500/40 dark:text-emerald-400 dark:hover:bg-emerald-500/10 dark:hover:text-emerald-300"
                                @click="emit('review', 'APPROVE')"
                            >
                                <Check />
                                Approve
                            </Button>
                        </span>
                    </TooltipTrigger>
                    <TooltipContent class="max-w-xs text-xs">GitHub doesn't let you approve your own pull request.</TooltipContent>
                </Tooltip>
                <Tooltip :disabled="permissions.can_approve">
                    <TooltipTrigger as-child>
                        <span class="inline-flex" :tabindex="permissions.can_approve ? undefined : 0">
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="!permissions.can_approve"
                                class="border-red-600/40 text-red-700 hover:bg-red-50 hover:text-red-800 dark:border-red-500/40 dark:text-red-400 dark:hover:bg-red-500/10 dark:hover:text-red-300"
                                @click="emit('review', 'REQUEST_CHANGES')"
                            >
                                <XCircle />
                                Request changes
                            </Button>
                        </span>
                    </TooltipTrigger>
                    <TooltipContent class="max-w-xs text-xs">GitHub doesn't let you request changes on your own pull request.</TooltipContent>
                </Tooltip>
                <Button variant="outline" size="sm" @click="emit('review', 'COMMENT')">
                    <MessageSquare />
                    Comment
                </Button>
                <RunReviewButton
                    :pull-request-id="pullRequest.id"
                    :review-prompt="reviewPrompt"
                    :can-run-review="permissions.can_run_review"
                    :has-runs="hasRuns"
                    :is-running="isReviewRunning"
                    :repository="pullRequest.repository"
                    :variant="isReviewNeeded ? 'default' : 'outline'"
                />
                <FixWithClaudeButton :permissions="permissions" :is-working="isChangingCode" @click="emit('fix')" />
            </div>
        </div>

        <div
            v-if="pullRequest.has_commits_since_my_review"
            class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
        >
            <AlertTriangle class="mt-0.5 size-4 shrink-0" />
            <p>{{ newCommitsMessage }}</p>
        </div>
    </header>
</template>
