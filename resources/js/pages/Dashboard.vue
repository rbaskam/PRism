<script setup lang="ts">
import EmptyState from '@/components/pull-requests/EmptyState.vue';
import PullRequestList from '@/components/pull-requests/PullRequestList.vue';
import UntrackedReviewRequestsNotice from '@/components/pull-requests/UntrackedReviewRequestsNotice.vue';
import { Button } from '@/components/ui/button';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useClock } from '@/composables/useClock';
import AppLayout from '@/layouts/AppLayout.vue';
import { timeAgo } from '@/lib/pull-requests';
import type { BreadcrumbItem, PullRequest } from '@/types';
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { Clock, FolderGit2, Info, PartyPopper } from 'lucide-vue-next';
import { computed, watch } from 'vue';

const props = defineProps<{
    pullRequests: PullRequest[];
    repositories: { id: number; full_name: string }[];
    /** "org/slug" teams the user belongs to. */
    teams: string[];
    /** "owner/name" repositories with review requests for the user that aren't tracked. */
    untrackedReviewRequests: string[];
    lastSyncedAt: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'My pull requests', href: route('dashboard') }];

// Pick up new review requests without a manual refresh. Naming the props keeps this a background request: one that
// reloads the whole page counts as the user being active, so the app would never lock itself with this page open.
usePoll(60000, { only: ['pullRequests', 'repositories', 'teams', 'untrackedReviewRequests', 'lastSyncedAt'] });

/*
 * While Claude is reviewing one of these pull requests, check back often, so its findings and the "AI review running"
 * badges change soon after it finishes instead of up to a minute later.
 */
const isClaudeReviewing = computed(() => props.pullRequests.some((pullRequest) => pullRequest.latest_review_run?.is_active));
const { start: startWatchingReviews, stop: stopWatchingReviews } = usePoll(
    10000,
    { only: ['pullRequests', 'claudeActivity', 'counts'] },
    { autoStart: false },
);

watch(isClaudeReviewing, (isReviewing) => (isReviewing ? startWatchingReviews() : stopWatchingReviews()), { immediate: true });

/** The "last synced" label moves on as time passes. */
const now = useClock();

const lastSyncedLabel = computed<string | null>(() => (props.lastSyncedAt ? timeAgo(props.lastSyncedAt, now.value) : null));

const lastSyncedTitle = computed<string | undefined>(() => (props.lastSyncedAt ? new Date(props.lastSyncedAt).toLocaleString() : undefined));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="My pull requests" />

        <template #header-actions>
            <!--
                What the page lists is one click away rather than a paragraph above the list: the list is what
                people come here for, and the top bar already names the page.
            -->
            <Tooltip>
                <TooltipTrigger as-child>
                    <Button variant="ghost" size="icon" class="size-7 text-muted-foreground" aria-label="What this page lists" data-page-help>
                        <Info class="size-4!" aria-hidden="true" />
                    </Button>
                </TooltipTrigger>
                <TooltipContent class="max-w-sm text-xs leading-relaxed">
                    Open pull requests across your {{ repositories.length }} tracked
                    {{ repositories.length === 1 ? 'repository' : 'repositories' }} that you opened, were asked to review (directly or via a team),
                    are assigned to, have reviewed or commented on, or were mentioned in.
                </TooltipContent>
            </Tooltip>
            <span class="flex items-center gap-1.5 text-xs text-muted-foreground" :title="lastSyncedTitle">
                <Clock class="size-3.5" />
                {{ lastSyncedLabel ? `Last synced ${lastSyncedLabel}` : 'Not synced yet' }}
            </span>
        </template>

        <div class="mx-auto flex w-full max-w-(--breakpoint-2xl) flex-1 flex-col gap-4 p-4 lg:p-6">
            <h1 class="sr-only">My pull requests</h1>

            <UntrackedReviewRequestsNotice :repositories="untrackedReviewRequests" />

            <PullRequestList
                :pull-requests="pullRequests"
                :repositories="repositories"
                :teams="teams"
                storage-key="dashboard"
                can-group-by-repository
            >
                <template #empty>
                    <EmptyState
                        v-if="repositories.length === 0"
                        :icon="FolderGit2"
                        title="You aren't tracking any repositories yet"
                        description="Choose the repositories you work in and the pull requests that need you will show up here."
                    >
                        <Button as-child size="sm">
                            <Link :href="route('settings.github')">Choose repositories</Link>
                        </Button>
                    </EmptyState>
                    <EmptyState
                        v-else
                        :icon="PartyPopper"
                        title="Nothing needs you right now"
                        description="No open pull requests in your tracked repositories involve you. New review requests appear here automatically."
                    >
                        <Button as-child size="sm" variant="outline">
                            <Link :href="route('repositories.index')">Browse repositories</Link>
                        </Button>
                    </EmptyState>
                </template>
            </PullRequestList>
        </div>
    </AppLayout>
</template>
