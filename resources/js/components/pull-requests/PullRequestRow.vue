<script setup lang="ts">
import ExternalLink from '@/components/ExternalLink.vue';
import { formatDateTime } from '@/components/pull-request/utils';
import AttentionBadge from '@/components/pull-requests/AttentionBadge.vue';
import SnoozeMenu from '@/components/pull-requests/SnoozeMenu.vue';
import UnseenFindingsDot from '@/components/pull-requests/UnseenFindingsDot.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import {
    attentionStyles,
    checksLabel,
    closedStateLabel,
    formatSnoozedUntil,
    ownReviewDecision,
    severityStyles,
    timeAgo,
    waitingTime,
} from '@/lib/pull-requests';
import { useClock } from '@/composables/useClock';
import { cn } from '@/lib/utils';
import type { FindingSeverity, PullRequest } from '@/types';
import { Link, router } from '@inertiajs/vue3';
import {
    AlarmClock,
    ArrowRight,
    CircleCheck,
    CircleDashed,
    CircleX,
    ExternalLink as ExternalLinkIcon,
    FileDiff,
    FilePen,
    GitCommitHorizontal,
    GitMerge,
    LoaderCircle,
    MessageSquare,
    RotateCcw,
    Sparkles,
    TriangleAlert,
    UserCheck,
    UserRound,
    Users,
} from 'lucide-vue-next';
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        pullRequest: PullRequest;
        /** Hide the repository name when the list is already scoped to one repository. */
        showRepository?: boolean;
        /** Show a checkbox, and toggle it when the row is clicked instead of opening the pull request. */
        selectable?: boolean;
        selected?: boolean;
    }>(),
    {
        showRepository: true,
        selectable: false,
        selected: false,
    },
);

const emit = defineEmits<{
    'update:selected': [selected: boolean];
}>();

const MAX_VISIBLE_LABELS = 3;

/** j/k and the arrow keys move focus between the rows' title links (see PullRequestList), so the whole row shows it. */
const keyboardFocusClass =
    'has-[[data-pull-request-link]:focus-visible]:ring-2 has-[[data-pull-request-link]:focus-visible]:ring-inset has-[[data-pull-request-link]:focus-visible]:ring-ring';

const numberFormat = new Intl.NumberFormat();
const now = useClock();

const style = computed(() => attentionStyles[props.pullRequest.attention]);
const checks = computed(() => checksLabel(props.pullRequest.checks_state));
const closedState = computed(() => closedStateLabel(props.pullRequest));
const checksIcon = computed(() => {
    switch (checks.value?.badge) {
        case 'success':
            return CircleCheck;
        case 'danger':
            return CircleX;
        default:
            return CircleDashed;
    }
});
/** Passing and running checks are an icon and plain text, so that failing ones are the only ones in a filled badge. */
const checksIconClass = computed(() => {
    switch (checks.value?.badge) {
        case 'success':
            return 'text-emerald-600 dark:text-emerald-400';
        case 'warning':
            return 'text-amber-600 dark:text-amber-400';
        default:
            return undefined;
    }
});
const reviewDecision = computed(() => ownReviewDecision(props.pullRequest));
/** How long the pull request has waited for the user's review, e.g. "3 days"; empty when that isn't known. */
const waited = computed(() => (props.pullRequest.attention === 'awaiting' ? waitingTime(props.pullRequest.awaiting_review_since, now.value) : ''));
const waitingTitle = computed(() =>
    waited.value ? `Your review was asked for on ${formatDateTime(props.pullRequest.awaiting_review_since)}` : undefined,
);
const isConflicting = computed(() => props.pullRequest.mergeable === 'CONFLICTING');
const reviewRun = computed(() => props.pullRequest.latest_review_run ?? null);
const openFindings = computed(() => props.pullRequest.open_findings_count ?? 0);
const unreadFindings = computed(() => props.pullRequest.unread_findings_count ?? 0);

const SEVERITIES: FindingSeverity[] = ['critical', 'high', 'medium', 'low'];

/** How many of the open findings are of each severity, worst first, leaving out the severities with none. */
const findingSeverities = computed(() =>
    SEVERITIES.map((severity) => ({
        severity,
        count: props.pullRequest.open_findings_by_severity?.[severity] ?? 0,
        style: severityStyles[severity],
    })).filter((entry) => entry.count > 0),
);
/** "OC" for octocat; punctuation in a login such as "a-dev" is skipped, so it shows "AD" rather than "A-". */
const authorInitials = computed(
    () =>
        (props.pullRequest.author_login ?? '?')
            .replace(/[^a-z0-9]/gi, '')
            .slice(0, 2)
            .toUpperCase() || '?',
);
const updatedAgo = computed(() => timeAgo(props.pullRequest.updated_at, now.value));
const updatedAtTitle = computed(() =>
    props.pullRequest.updated_at ? `Updated ${new Date(props.pullRequest.updated_at).toLocaleString()}` : undefined,
);

/** GitHub sends label colours as hex without the leading "#". */
function labelColor(color: string | null | undefined): string | null {
    const hex = (color ?? '').replace(/^#/, '');

    return /^[0-9a-f]{6}$/i.test(hex) ? `#${hex}` : null;
}

const visibleLabels = computed(() =>
    props.pullRequest.labels.slice(0, MAX_VISIBLE_LABELS).map((label) => ({ name: label.name, color: labelColor(label.color) })),
);
const hiddenLabels = computed(() => props.pullRequest.labels.slice(MAX_VISIBLE_LABELS));

/**
 * The whole row opens the pull request, or selects it while the list is selecting, except clicks on links/buttons
 * inside it or when the user is selecting text.
 */
function visitPullRequest(event: MouseEvent): void {
    const target = event.target instanceof Element ? event.target : null;

    if (event.defaultPrevented || target?.closest('a, button') || window.getSelection()?.toString()) {
        return;
    }

    if (props.selectable) {
        emit('update:selected', !props.selected);

        return;
    }

    router.visit(route('pull-requests.show', { pullRequest: props.pullRequest.id }));
}

const hasStatusBadges = computed(
    () =>
        props.pullRequest.attention !== 'none' ||
        props.pullRequest.snoozed_until !== null ||
        props.pullRequest.is_review_requested_directly ||
        props.pullRequest.requested_via_teams.length > 0 ||
        props.pullRequest.answered_team_requests.length > 0 ||
        props.pullRequest.has_commits_since_my_review ||
        props.pullRequest.is_assigned_to_me ||
        openFindings.value > 0 ||
        reviewRun.value?.is_active === true ||
        reviewRun.value?.status === 'failed',
);
</script>

<template>
    <div
        data-pull-request-row
        :class="
            cn(
                'group flex cursor-pointer flex-col gap-x-4 gap-y-2 border-l-[3px] py-3 pr-4 pl-3 transition-colors focus-within:bg-accent/50 hover:bg-accent/50 sm:flex-row sm:pl-4',
                keyboardFocusClass,
                style.border,
                selected && 'bg-primary/5 hover:bg-primary/10',
            )
        "
        :data-selected="selectable ? selected : undefined"
        @click="visitPullRequest"
    >
        <div class="flex min-w-0 flex-1 gap-3">
            <Checkbox
                v-if="selectable"
                class="mt-1.5"
                :checked="selected"
                :aria-label="`Select #${pullRequest.number} ${pullRequest.title}`"
                @update:checked="(checked: boolean | 'indeterminate') => emit('update:selected', checked === true)"
            />
            <Avatar class="mt-0.5 h-8 w-8 text-[0.625rem]">
                <AvatarImage v-if="pullRequest.author_avatar_url" :src="pullRequest.author_avatar_url" :alt="pullRequest.author_login ?? ''" />
                <AvatarFallback>{{ authorInitials }}</AvatarFallback>
            </Avatar>

            <div class="space-y-1 min-w-0 flex-1">
                <div class="flex min-w-0 items-center gap-1.5 text-xs text-muted-foreground">
                    <span v-if="showRepository && pullRequest.repository" class="truncate" data-repository>{{
                        pullRequest.repository.full_name
                    }}</span>
                    <span class="shrink-0 tabular-nums">#{{ pullRequest.number }}</span>
                    <span aria-hidden="true">·</span>
                    <span class="shrink-0 truncate">{{ pullRequest.author_login ?? 'unknown' }}</span>
                    <!--
                        The branches take the room the names before them leave: a long branch is cut short before the
                        repository or the author is, and the branch it merges into keeps up to half of that room. With
                        too little room left to read a name, the branches are left out.
                    -->
                    <span
                        v-if="pullRequest.head_ref"
                        class="@container hidden min-w-0 flex-1 md:block"
                        :title="`${pullRequest.head_ref} → ${pullRequest.base_ref ?? ''}`"
                        data-branches
                    >
                        <span class="hidden items-center gap-1.5 @min-[8rem]:flex">
                            <span aria-hidden="true">·</span>
                            <span class="flex min-w-0 items-center gap-1 font-mono text-[0.6875rem]">
                                <span class="truncate">{{ pullRequest.head_ref }}</span>
                                <ArrowRight class="size-3 shrink-0" />
                                <span class="max-w-[50%] shrink-0 truncate">{{ pullRequest.base_ref }}</span>
                            </span>
                        </span>
                    </span>
                </div>

                <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                    <UnseenFindingsDot v-if="pullRequest.has_unseen_findings" />
                    <Link
                        data-pull-request-link
                        :href="route('pull-requests.show', { pullRequest: pullRequest.id })"
                        class="max-w-full truncate rounded-sm text-sm font-medium text-foreground outline-hidden hover:underline focus-visible:underline"
                        :title="pullRequest.title"
                    >
                        {{ pullRequest.title }}
                    </Link>
                    <Badge v-if="closedState" :variant="closedState.badge" class="px-1.5 py-0 text-[0.6875rem]">{{ closedState.label }}</Badge>
                    <Badge v-if="pullRequest.is_draft" variant="outline" class="px-1.5 py-0 text-[0.6875rem] text-muted-foreground">Draft</Badge>
                    <span
                        v-for="label in visibleLabels"
                        :key="label.name"
                        class="inline-flex max-w-40 items-center gap-1 rounded-full border px-1.5 text-[0.6875rem] leading-[1.125rem] text-muted-foreground"
                        :style="label.color ? { borderColor: `${label.color}80` } : undefined"
                    >
                        <span
                            class="size-2 shrink-0 rounded-full bg-muted-foreground/40"
                            :style="label.color ? { backgroundColor: label.color } : undefined"
                        />
                        <span class="truncate">{{ label.name }}</span>
                    </span>
                    <span
                        v-if="hiddenLabels.length > 0"
                        class="text-[0.6875rem] text-muted-foreground"
                        :title="hiddenLabels.map((label) => label.name).join(', ')"
                    >
                        +{{ hiddenLabels.length }}
                    </span>
                </div>

                <!--
                    One filled badge says where the pull request stands, the facts behind it follow as icons and plain
                    text, and what Claude found comes last as a group of its own.
                -->
                <div v-if="hasStatusBadges" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 pt-0.5">
                    <AttentionBadge v-if="pullRequest.attention !== 'none'" :attention="pullRequest.attention" :title="waitingTitle">
                        <span v-if="waited" class="font-normal" data-review-waiting>for {{ waited }}</span>
                    </AttentionBadge>
                    <Badge v-if="reviewDecision" :variant="reviewDecision.badge" :title="reviewDecision.title">
                        <component :is="reviewDecision.icon" />
                        {{ reviewDecision.label }}
                    </Badge>
                    <Badge v-if="pullRequest.snoozed_until" variant="plain" :title="`Snoozed until ${formatSnoozedUntil(pullRequest.snoozed_until)}`">
                        <AlarmClock />
                        Snoozed until {{ formatSnoozedUntil(pullRequest.snoozed_until) }}
                    </Badge>
                    <Badge v-if="pullRequest.is_review_requested_directly" variant="plain" title="Your review was requested by name">
                        <UserRound />
                        Requested from you
                    </Badge>
                    <Badge
                        v-if="pullRequest.attention === 'awaiting' && pullRequest.my_review_state === 'DISMISSED'"
                        variant="plain"
                        title="GitHub dismissed your review, usually because new commits were pushed, so it needs your review again"
                    >
                        <RotateCcw />
                        Your review was dismissed
                    </Badge>
                    <Badge
                        v-if="pullRequest.attention === 'awaiting' && pullRequest.has_unsubmitted_review"
                        variant="plain"
                        title="You started a review but haven't submitted it yet"
                    >
                        <FilePen />
                        Review not submitted
                    </Badge>
                    <Badge
                        v-for="team in pullRequest.requested_via_teams"
                        :key="team"
                        variant="plain"
                        class="max-w-full"
                        :title="`Review requested from the @${team} team, which you are a member of`"
                    >
                        <Users />
                        <span class="truncate">via @{{ team }}</span>
                    </Badge>
                    <!-- With no review of the user's own, whoever answered the team's request was a teammate. -->
                    <template v-if="pullRequest.attention === 'none'">
                        <Badge
                            v-for="team in pullRequest.answered_team_requests"
                            :key="`answered:${team}`"
                            variant="plain"
                            class="max-w-full"
                            :title="`Review was requested from the @${team} team, which you are a member of, and a teammate has reviewed it`"
                        >
                            <Users />
                            <span class="truncate">via @{{ team }} · reviewed by a teammate</span>
                        </Badge>
                    </template>
                    <Badge v-if="pullRequest.is_assigned_to_me && pullRequest.attention !== 'assigned'" variant="plain">
                        <UserCheck />
                        Assigned to you
                    </Badge>
                    <Badge
                        v-if="pullRequest.has_commits_since_my_review"
                        variant="plain"
                        class="font-medium text-amber-700 dark:text-amber-300"
                        title="Commits were pushed after your review"
                    >
                        <GitCommitHorizontal />
                        New commits since your review
                    </Badge>
                    <!--
                        What Claude found stays together when the line wraps. The total is plain text, because the
                        severities beside it add up to it: they are the part that is filled.
                    -->
                    <span v-if="openFindings > 0" class="inline-flex flex-wrap items-center gap-x-2 gap-y-1">
                        <Badge
                            variant="plain"
                            class="font-medium text-violet-700 dark:text-violet-300"
                            :title="`${openFindings} open AI finding${openFindings === 1 ? '' : 's'}${unreadFindings > 0 ? `, ${unreadFindings} unread` : ''}`"
                            data-open-findings
                        >
                            <Sparkles />
                            {{ openFindings }} AI finding{{ openFindings === 1 ? '' : 's' }}
                            <template v-if="unreadFindings > 0">· {{ unreadFindings }} unread</template>
                        </Badge>
                        <span v-if="findingSeverities.length > 0" class="inline-flex items-center gap-1" data-finding-severities>
                            <Badge
                                v-for="entry in findingSeverities"
                                :key="entry.severity"
                                :variant="entry.style.badge"
                                class="px-1.5 text-[0.625rem] tracking-wide uppercase"
                                :title="`${entry.count} open ${entry.style.label.toLowerCase()} finding${entry.count === 1 ? '' : 's'}`"
                            >
                                <span class="tabular-nums">{{ entry.count }}</span>
                                {{ entry.style.label }}
                            </Badge>
                        </span>
                    </span>
                    <Badge v-if="reviewRun?.is_active" variant="plain" class="font-medium text-violet-700 dark:text-violet-300">
                        <LoaderCircle class="animate-spin" />
                        <span class="animate-pulse">{{ reviewRun.status === 'queued' ? 'AI review queued' : 'AI reviewing…' }}</span>
                    </Badge>
                    <Badge
                        v-else-if="reviewRun?.status === 'failed'"
                        variant="plain"
                        class="font-medium text-red-700 dark:text-red-400"
                        :title="reviewRun.error ?? undefined"
                    >
                        <TriangleAlert />
                        AI review failed
                    </Badge>
                </div>
            </div>
        </div>

        <!-- Each line sits level with the one beside it: the time with the author, the size with the title, the checks with the status. -->
        <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1 pl-11 text-xs text-muted-foreground sm:flex-col sm:items-end sm:pl-0">
            <div class="flex h-4 items-center gap-2">
                <SnoozeMenu :pull-request="pullRequest" compact />
                <ExternalLink
                    :href="pullRequest.html_url"
                    class="rounded p-0.5 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100 hover:text-foreground focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                    title="Open on GitHub"
                >
                    <ExternalLinkIcon class="size-3.5" />
                    <span class="sr-only">Open on GitHub</span>
                </ExternalLink>
                <time :datetime="pullRequest.updated_at ?? undefined" :title="updatedAtTitle">{{ updatedAgo }}</time>
            </div>

            <div class="flex h-5 items-center gap-2.5 tabular-nums">
                <span :title="`${numberFormat.format(pullRequest.additions)} additions, ${numberFormat.format(pullRequest.deletions)} deletions`">
                    <span class="text-emerald-600 dark:text-emerald-400">+{{ numberFormat.format(pullRequest.additions) }}</span>
                    <span class="ml-1 text-red-600 dark:text-red-400">−{{ numberFormat.format(pullRequest.deletions) }}</span>
                </span>
                <span
                    class="flex items-center gap-1"
                    :title="`${pullRequest.changed_files} file${pullRequest.changed_files === 1 ? '' : 's'} changed`"
                >
                    <FileDiff class="size-3.5" />
                    {{ pullRequest.changed_files }}
                </span>
                <span class="flex items-center gap-1" :title="`${pullRequest.comments_count} comment${pullRequest.comments_count === 1 ? '' : 's'}`">
                    <MessageSquare class="size-3.5" />
                    {{ pullRequest.comments_count }}
                </span>
            </div>

            <div v-if="checks || isConflicting" class="flex min-h-[1.375rem] items-center gap-1.5 sm:pt-0.5">
                <Badge v-if="checks" :variant="checks.badge === 'danger' ? 'danger' : 'plain'">
                    <component :is="checksIcon" :class="checksIconClass" />
                    {{ checks.label }}
                </Badge>
                <Badge v-if="isConflicting" variant="danger" title="This branch has merge conflicts">
                    <GitMerge />
                    Conflicts
                </Badge>
            </div>
        </div>
    </div>
</template>
