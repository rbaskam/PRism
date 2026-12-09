<script setup lang="ts">
import BulkReviewDialog from '@/components/pull-requests/BulkReviewDialog.vue';
import EmptyState from '@/components/pull-requests/EmptyState.vue';
import PullRequestFilters from '@/components/pull-requests/PullRequestFilters.vue';
import PullRequestRow from '@/components/pull-requests/PullRequestRow.vue';
import PullRequestStats from '@/components/pull-requests/PullRequestStats.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Switch } from '@/components/ui/switch';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import {
    attentionFilterOptions,
    isSnoozed,
    sortOptions,
    summarisePullRequests,
    usePullRequestFilters,
    type PullRequestSort,
    type PullRequestStatKey,
} from '@/composables/usePullRequestFilters';
import type { PullRequest, SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { useEventListener, useStorage } from '@vueuse/core';
import {
    AlarmClock,
    ChevronRight,
    ChevronsDownUp,
    ChevronsUpDown,
    FilterX,
    GitPullRequest,
    ListChecks,
    LoaderCircle,
    Minus,
    SearchX,
    Sparkles,
    X,
} from 'lucide-vue-next';
import { computed, ref, useTemplateRef, watch } from 'vue';

const props = withDefaults(
    defineProps<{
        pullRequests: PullRequest[];
        /** Filters are remembered per page under this key. */
        storageKey: string;
        teams?: string[];
        /** When given, the filters include a repository select. */
        repositories?: { id: number; full_name: string }[] | null;
        canGroupByRepository?: boolean;
        showRepository?: boolean;
    }>(),
    {
        teams: () => [],
        repositories: null,
        canGroupByRepository: false,
        showRepository: true,
    },
);

const { filters, visiblePullRequests, activeFilterCount, updateFilter, clearFilters } = usePullRequestFilters(
    props.storageKey,
    () => props.pullRequests,
);

/** Closed and snoozed pull requests only count when "Recently closed" or "Snoozed" is on. */
const pullRequestsInScope = computed(() =>
    props.pullRequests.filter(
        (pullRequest) => (filters.value.showClosed || pullRequest.state === 'open') && (filters.value.showSnoozed || !isSnoozed(pullRequest)),
    ),
);

const snoozedCount = computed(() => props.pullRequests.filter((pullRequest) => pullRequest.state === 'open' && isSnoozed(pullRequest)).length);

/** Recently closed pull requests are sent too, but with none open the page shows its empty state, not empty filters. */
const hasOpenPullRequests = computed(() => props.pullRequests.some((pullRequest) => pullRequest.state === 'open'));
const closedCount = computed(() => props.pullRequests.filter((pullRequest) => pullRequest.state !== 'open').length);

const stats = computed(() => summarisePullRequests(pullRequestsInScope.value));

/** Forget a remembered repository filter once that repository is no longer listed (e.g. it was untracked). */
watch(
    () => props.repositories,
    (repositories) => {
        const selected = filters.value.repository;

        if (selected !== '' && !repositories?.some((repository) => String(repository.id) === selected)) {
            updateFilter('repository', '');
        }
    },
    { immediate: true },
);

interface ActiveFilter {
    key: string;
    label: string;
    remove: () => void;
}

/** Every filter that narrows the list, spelled out so it's obvious why pull requests are hidden. */
const activeFilters = computed<ActiveFilter[]>(() => {
    const current = filters.value;
    const active: ActiveFilter[] = [];

    if (current.search.trim() !== '') {
        active.push({ key: 'search', label: `Search: “${current.search.trim()}”`, remove: () => updateFilter('search', '') });
    }

    for (const attention of current.attention) {
        const label = attentionFilterOptions.find((option) => option.value === attention)?.label ?? attention;
        active.push({
            key: `attention:${attention}`,
            label: `Status: ${label}`,
            remove: () =>
                updateFilter(
                    'attention',
                    current.attention.filter((value) => value !== attention),
                ),
        });
    }

    if (current.repository !== '') {
        const repository = props.repositories?.find((candidate) => String(candidate.id) === current.repository);
        active.push({ key: 'repository', label: `Repository: ${repository?.full_name ?? 'unknown'}`, remove: () => updateFilter('repository', '') });
    }

    if (current.requested !== 'any') {
        const label =
            current.requested === 'direct'
                ? 'Requested from you directly'
                : current.requested === 'team'
                  ? 'Requested via any team'
                  : `Requested via @${current.requested.slice('team:'.length)}`;
        active.push({ key: 'requested', label, remove: () => updateFilter('requested', 'any') });
    }

    const toggles = [
        ['hideDrafts', 'Drafts hidden'],
        ['onlyWithFindings', 'With AI findings'],
        ['onlyFailingChecks', 'Failing checks'],
        ['showClosed', 'Including recently closed'],
        ['showSnoozed', 'Including snoozed'],
    ] as const;

    for (const [key, label] of toggles) {
        if (current[key]) {
            active.push({ key, label, remove: () => updateFilter(key, false) });
        }
    }

    return active;
});

const activeStats = computed<PullRequestStatKey[]>(() => {
    const active: PullRequestStatKey[] = [];

    if (filters.value.attention.length === 1) {
        const [attention] = filters.value.attention;

        if (attention === 'awaiting' || attention === 'approved' || attention === 'changes_requested' || attention === 'authored') {
            active.push(attention);
        }
    }

    if (filters.value.requested === 'team') {
        active.push('via_teams');
    }

    return active;
});

/** Clicking a summary card applies its filter, or removes it again when it is already applied. */
function selectStat(key: PullRequestStatKey): void {
    const isActive = activeStats.value.includes(key);

    if (key === 'via_teams') {
        updateFilter('requested', isActive ? 'any' : 'team');

        return;
    }

    updateFilter('attention', isActive ? [] : [key]);
}

interface RepositoryGroup {
    id: number;
    fullName: string;
    pullRequests: PullRequest[];
    awaiting: number;
    approved: number;
    /** "AI review running", "2 AI reviews running · 1 queued"…, or null while Claude isn't reviewing any of them. */
    aiReviews: string | null;
}

/**
 * What Claude is doing across these pull requests, for a badge: "AI review running", "2 AI reviews running · 1 queued",
 * "AI review queued"… Null when none of them has a review running or waiting.
 */
function aiReviewsLabel(pullRequests: PullRequest[]): string | null {
    const active = pullRequests.map((pullRequest) => pullRequest.latest_review_run).filter((run) => run?.is_active);
    const running = active.filter((run) => run?.status === 'running').length;
    const queued = active.length - running;
    const count = (reviews: number, state: string): string => (reviews === 1 ? `AI review ${state}` : `${reviews} AI reviews ${state}`);

    if (active.length === 0) {
        return null;
    }

    if (running === 0) {
        return count(queued, 'queued');
    }

    return queued > 0 ? `${count(running, 'running')} · ${queued} queued` : count(running, 'running');
}

const aiReviewBadgeClass = 'border-violet-300 text-violet-700 dark:border-violet-500/40 dark:text-violet-300';

/** Shown above the list. With groups, each group's own badge says it instead. */
const visibleAiReviews = computed(() => aiReviewsLabel(visiblePullRequests.value));

/*
 * Rows fade in when a pull request arrives, fade out when it leaves, and slide to their new place when the order
 * changes, instead of the list jumping. The leaving row steps out of the layout so the rows below can slide up under
 * it. Nothing moves for people who asked their system for less motion.
 */
const rowTransition = {
    moveClass: 'transition-transform! duration-300! ease-out motion-reduce:transition-none!',
    enterActiveClass: 'transition-[opacity,transform,translate]! duration-300! ease-out motion-reduce:transition-none!',
    enterFromClass: '-translate-y-1 opacity-0',
    leaveActiveClass: 'absolute inset-x-0 transition-opacity! duration-200! ease-in motion-reduce:transition-none!',
    leaveToClass: 'opacity-0',
};

const isGrouped = computed(() => props.canGroupByRepository && filters.value.groupByRepository);

/** Groups keep the order of the sorted list, so the chosen sort decides which repository comes first. */
const groups = computed<RepositoryGroup[]>(() => {
    const byRepository = new Map<number, RepositoryGroup>();

    for (const pullRequest of visiblePullRequests.value) {
        const id = pullRequest.repository?.id ?? 0;
        let group = byRepository.get(id);

        if (!group) {
            group = {
                id,
                fullName: pullRequest.repository?.full_name ?? 'Unknown repository',
                pullRequests: [],
                awaiting: 0,
                approved: 0,
                aiReviews: null,
            };
            byRepository.set(id, group);
        }

        group.pullRequests.push(pullRequest);
        group.awaiting += pullRequest.attention === 'awaiting' ? 1 : 0;
        group.approved += pullRequest.attention === 'approved' ? 1 : 0;
    }

    return [...byRepository.values()].map((group) => ({ ...group, aiReviews: aiReviewsLabel(group.pullRequests) }));
});

const collapsedRepositories = useStorage<number[]>(`prism:collapsed-repositories:${props.storageKey}`, []);

function setGroupOpen(repositoryId: number, open: boolean): void {
    const others = collapsedRepositories.value.filter((id) => id !== repositoryId);

    collapsedRepositories.value = open ? others : [...others, repositoryId];
}

const areAllGroupsCollapsed = computed(
    () => groups.value.length > 0 && groups.value.every((group) => collapsedRepositories.value.includes(group.id)),
);

function toggleAllGroups(): void {
    collapsedRepositories.value = areAllGroupsCollapsed.value ? [] : groups.value.map((group) => group.id);
}

/*
 * "Select" turns on checkboxes, so several pull requests can be reviewed with AI at once. Only the selected pull
 * requests still on screen count: one a filter hides stays selected, but isn't reviewed until it is shown again.
 */
const isSelecting = ref(false);
const selectedIds = ref(new Set<number>());
const isBulkReviewOpen = ref(false);
const page = usePage<SharedData>();
const isClaudeConfigured = computed(() => page.props.claude?.configured ?? false);

const selectedPullRequests = computed(() => visiblePullRequests.value.filter((pullRequest) => selectedIds.value.has(pullRequest.id)));

function setSelected(pullRequests: PullRequest[], selected: boolean): void {
    const ids = new Set(selectedIds.value);

    for (const pullRequest of pullRequests) {
        if (selected) {
            ids.add(pullRequest.id);
        } else {
            ids.delete(pullRequest.id);
        }
    }

    selectedIds.value = ids;
}

/** For a "select all" checkbox: ticked when all of them are selected, a dash when only some are. */
function selectionState(pullRequests: PullRequest[]): boolean | 'indeterminate' {
    const selected = pullRequests.filter((pullRequest) => selectedIds.value.has(pullRequest.id)).length;

    if (selected === 0) {
        return false;
    }

    return selected === pullRequests.length ? true : 'indeterminate';
}

/** A dash or an empty box selects all of them, a tick clears them. */
function toggleAll(pullRequests: PullRequest[]): void {
    setSelected(pullRequests, selectionState(pullRequests) !== true);
}

const allVisibleSelectionState = computed(() => selectionState(visiblePullRequests.value));

function stopSelecting(): void {
    isSelecting.value = false;
    isBulkReviewOpen.value = false;
    selectedIds.value = new Set();
}

const rowsElement = useTemplateRef<HTMLElement>('rows');

function isTypingInField(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
}

/**
 * j/k move focus to the next and previous pull request, starting at the first one, and ↓/↑ do the same while a row
 * has focus. Focus lands on the row's title link, so Enter opens it. Keys typed in a field, or in an open menu or
 * dialog, are left alone.
 */
useEventListener(document, 'keydown', (event: KeyboardEvent) => {
    const isNext = event.key === 'j' || event.key === 'ArrowDown';
    const isPrevious = event.key === 'k' || event.key === 'ArrowUp';

    if (!(isNext || isPrevious) || event.defaultPrevented || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) {
        return;
    }

    const target = event.target instanceof Element ? event.target : null;

    if (isTypingInField(target) || target?.closest('[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]')) {
        return;
    }

    // Rows in collapsed repository groups aren't rendered, so these are exactly the rows on screen, in order.
    const links = [...(rowsElement.value?.querySelectorAll<HTMLElement>('[data-pull-request-link]') ?? [])];
    const currentRow = target?.closest('[data-pull-request-row]');
    const current = currentRow ? links.findIndex((link) => currentRow.contains(link)) : -1;

    if (links.length === 0 || (current === -1 && event.key.startsWith('Arrow'))) {
        return;
    }

    const next = current === -1 ? 0 : Math.min(Math.max(current + (isNext ? 1 : -1), 0), links.length - 1);

    event.preventDefault();
    links[next].focus({ preventScroll: true });
    (links[next].closest('[data-pull-request-row]') ?? links[next]).scrollIntoView({ block: 'nearest' });
});
</script>

<template>
    <div class="flex flex-col gap-4">
        <template v-if="!hasOpenPullRequests && !filters.showClosed">
            <div class="rounded-lg border border-dashed">
                <slot name="empty">
                    <EmptyState :icon="GitPullRequest" title="No open pull requests" description="There is nothing here right now." />
                </slot>
            </div>
            <p v-if="closedCount > 0" class="text-center text-sm text-muted-foreground">
                {{ closedCount }} pull request{{ closedCount === 1 ? ' was' : 's were' }} closed or merged recently.
                <Button variant="link" class="h-auto p-0" @click="updateFilter('showClosed', true)">Show recently closed</Button>
            </p>
        </template>

        <template v-else>
            <PullRequestStats :stats="stats" :active="activeStats" @select="selectStat" />

            <PullRequestFilters v-model="filters" :stats="stats" :teams="teams" :repositories="repositories" :snoozed-count="snoozedCount" />

            <div class="flex flex-col gap-2">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 text-xs text-muted-foreground">
                    <span aria-live="polite">
                        Showing <span class="font-medium text-foreground tabular-nums">{{ visiblePullRequests.length }}</span> of
                        <span class="tabular-nums">{{ pullRequestsInScope.length }}</span> pull request{{
                            pullRequestsInScope.length === 1 ? '' : 's'
                        }}
                    </span>
                    <Badge v-if="visibleAiReviews && !isGrouped" variant="outline" :class="aiReviewBadgeClass" data-ai-reviews-running>
                        <LoaderCircle class="animate-spin" />
                        {{ visibleAiReviews }}
                    </Badge>
                    <div v-if="activeFilters.length > 0" class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Active filters">
                        <span>Filtered by</span>
                        <button
                            v-for="filter in activeFilters"
                            :key="filter.key"
                            type="button"
                            class="inline-flex h-6 items-center gap-1 rounded-full border border-primary/40 bg-primary/10 pr-1.5 pl-2 font-medium text-foreground transition-colors hover:bg-primary/20 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                            :title="`Remove the filter “${filter.label}”`"
                            @click="filter.remove()"
                        >
                            {{ filter.label }}
                            <X class="size-3" aria-hidden="true" />
                        </button>
                        <Button variant="ghost" size="sm" class="h-6 gap-1 px-2 text-xs" @click="clearFilters">
                            <FilterX class="size-3.5!" />
                            Clear all
                        </Button>
                    </div>

                    <div class="ml-auto flex flex-wrap items-center gap-3">
                        <Button
                            v-if="!isSelecting && visiblePullRequests.length > 0"
                            variant="ghost"
                            size="sm"
                            class="h-7 gap-1.5 px-2 text-xs"
                            title="Select pull requests to review them with AI"
                            @click="isSelecting = true"
                        >
                            <ListChecks class="size-3.5!" />
                            Select
                        </Button>
                        <template v-if="canGroupByRepository">
                            <Button
                                v-if="isGrouped && groups.length > 1"
                                variant="ghost"
                                size="sm"
                                class="h-7 gap-1.5 px-2 text-xs"
                                @click="toggleAllGroups"
                            >
                                <component :is="areAllGroupsCollapsed ? ChevronsUpDown : ChevronsDownUp" class="size-3.5!" />
                                {{ areAllGroupsCollapsed ? 'Expand all' : 'Collapse all' }}
                            </Button>
                            <div class="flex items-center gap-2">
                                <Switch
                                    id="group-by-repository"
                                    :checked="filters.groupByRepository"
                                    @update:checked="(value: boolean) => updateFilter('groupByRepository', value)"
                                />
                                <Label for="group-by-repository" class="cursor-pointer text-xs font-medium text-foreground"
                                    >Group by repository</Label
                                >
                            </div>
                        </template>

                        <NativeSelect
                            :model-value="filters.sort"
                            class="w-52"
                            aria-label="Sort pull requests"
                            @update:model-value="(value) => updateFilter('sort', String(value ?? 'updated') as PullRequestSort)"
                        >
                            <option v-for="option in sortOptions" :key="option.value" :value="option.value">Sort: {{ option.label }}</option>
                        </NativeSelect>
                    </div>
                </div>

                <div ref="rows" class="overflow-hidden rounded-lg border bg-card shadow-xs">
                    <EmptyState
                        v-if="visiblePullRequests.length === 0 && activeFilterCount === 0 && snoozedCount > 0"
                        :icon="AlarmClock"
                        :title="`Everything here is snoozed (${snoozedCount})`"
                        description="Snoozed pull requests come back when the snooze ends or new commits are pushed."
                    >
                        <Button variant="outline" size="sm" @click="updateFilter('showSnoozed', true)">
                            <AlarmClock />
                            Show snoozed
                        </Button>
                    </EmptyState>
                    <EmptyState
                        v-else-if="visiblePullRequests.length === 0"
                        :icon="SearchX"
                        title="No pull requests match your filters"
                        description="Try removing a filter or searching for something else."
                    >
                        <Button variant="outline" size="sm" @click="clearFilters">
                            <FilterX />
                            Clear filters
                        </Button>
                    </EmptyState>

                    <TransitionGroup v-else-if="!isGrouped" tag="div" class="relative divide-y" v-bind="rowTransition">
                        <PullRequestRow
                            v-for="pullRequest in visiblePullRequests"
                            :key="pullRequest.id"
                            :pull-request="pullRequest"
                            :show-repository="showRepository"
                            :selectable="isSelecting"
                            :selected="selectedIds.has(pullRequest.id)"
                            @update:selected="(selected: boolean) => setSelected([pullRequest], selected)"
                        />
                    </TransitionGroup>

                    <TransitionGroup v-else tag="div" class="relative divide-y" v-bind="rowTransition">
                        <Collapsible
                            v-for="group in groups"
                            :key="group.id"
                            v-slot="{ open }"
                            :open="!collapsedRepositories.includes(group.id)"
                            @update:open="(isOpen: boolean) => setGroupOpen(group.id, isOpen)"
                        >
                            <div class="flex items-center gap-2 bg-muted/40 py-2 pr-4 pl-2">
                                <!-- Lined up with the checkboxes of the rows below (their 3px border and 16px padding). -->
                                <Checkbox
                                    v-if="isSelecting"
                                    class="ml-[11px]"
                                    :checked="selectionState(group.pullRequests)"
                                    :aria-label="`Select every pull request in ${group.fullName}`"
                                    @update:checked="toggleAll(group.pullRequests)"
                                >
                                    <Minus v-if="selectionState(group.pullRequests) === 'indeterminate'" class="size-3.5 stroke-3" />
                                </Checkbox>
                                <CollapsibleTrigger
                                    class="flex min-w-0 flex-1 items-center gap-2 rounded-md px-2 py-1 text-left text-sm font-medium hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                                >
                                    <ChevronRight class="size-4 shrink-0 text-muted-foreground transition-transform" :class="{ 'rotate-90': open }" />
                                    <span class="truncate">{{ group.fullName }}</span>
                                    <span class="rounded-full bg-muted px-1.5 text-xs text-muted-foreground tabular-nums">{{
                                        group.pullRequests.length
                                    }}</span>
                                    <Badge v-if="group.awaiting > 0" variant="danger">{{ group.awaiting }} awaiting</Badge>
                                    <Badge v-if="group.approved > 0" variant="success">{{ group.approved }} approved</Badge>
                                    <Badge v-if="group.aiReviews" variant="outline" :class="aiReviewBadgeClass" data-ai-reviews-running>
                                        <LoaderCircle class="animate-spin" />
                                        {{ group.aiReviews }}
                                    </Badge>
                                </CollapsibleTrigger>
                                <Link
                                    v-if="group.id"
                                    :href="route('repositories.show', { repository: group.id })"
                                    class="shrink-0 text-xs text-muted-foreground hover:text-foreground hover:underline"
                                >
                                    View repository
                                </Link>
                            </div>
                            <CollapsibleContent>
                                <TransitionGroup tag="div" class="relative divide-y border-t" v-bind="rowTransition">
                                    <PullRequestRow
                                        v-for="pullRequest in group.pullRequests"
                                        :key="pullRequest.id"
                                        :pull-request="pullRequest"
                                        :show-repository="false"
                                        :selectable="isSelecting"
                                        :selected="selectedIds.has(pullRequest.id)"
                                        @update:selected="(selected: boolean) => setSelected([pullRequest], selected)"
                                    />
                                </TransitionGroup>
                            </CollapsibleContent>
                        </Collapsible>
                    </TransitionGroup>
                </div>

                <!-- Stays in view at the bottom of the window while the list scrolls under it. -->
                <div
                    v-if="isSelecting && visiblePullRequests.length > 0"
                    class="sticky bottom-4 z-20 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border bg-card py-2 pr-2 pl-[19px] shadow-lg"
                    role="region"
                    aria-label="Selected pull requests"
                    data-selection-bar
                >
                    <Checkbox id="select-all-pull-requests" :checked="allVisibleSelectionState" @update:checked="toggleAll(visiblePullRequests)">
                        <Minus v-if="allVisibleSelectionState === 'indeterminate'" class="size-3.5 stroke-3" />
                    </Checkbox>
                    <Label for="select-all-pull-requests" class="cursor-pointer text-sm font-normal" aria-live="polite">
                        <template v-if="selectedPullRequests.length > 0">
                            <span class="font-medium tabular-nums">{{ selectedPullRequests.length }}</span> of
                            <span class="tabular-nums">{{ visiblePullRequests.length }}</span> selected
                        </template>
                        <span v-else class="text-muted-foreground"
                            >Select all {{ visiblePullRequests.length }}, or pick pull requests to review with AI</span
                        >
                    </Label>

                    <div class="ml-auto flex items-center gap-2">
                        <Button variant="ghost" size="sm" @click="stopSelecting">Cancel</Button>
                        <Tooltip v-if="!isClaudeConfigured">
                            <TooltipTrigger as-child>
                                <span tabindex="0" class="inline-flex">
                                    <Button size="sm" disabled>
                                        <Sparkles />
                                        Review with AI
                                    </Button>
                                </span>
                            </TooltipTrigger>
                            <TooltipContent class="max-w-xs text-xs">
                                Claude isn't connected yet.
                                <Link :href="route('settings.claude')" class="font-medium underline underline-offset-2"
                                    >Connect Claude in Settings</Link
                                >
                                to run AI reviews.
                            </TooltipContent>
                        </Tooltip>
                        <Button v-else size="sm" :disabled="selectedPullRequests.length === 0" @click="isBulkReviewOpen = true">
                            <Sparkles />
                            {{ selectedPullRequests.length > 0 ? `Review ${selectedPullRequests.length} with AI` : 'Review with AI' }}
                        </Button>
                    </div>
                </div>

                <BulkReviewDialog v-model:open="isBulkReviewOpen" :pull-requests="selectedPullRequests" @started="stopSelecting" />
            </div>
        </template>
    </div>
</template>
