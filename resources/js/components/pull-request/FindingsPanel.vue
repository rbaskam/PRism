<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { findingStatusLabels, severityStyles } from '@/lib/pull-requests';
import { filterChipClass } from '@/lib/utils';
import type { FindingSeverity, FindingStatus, PullRequest, PullRequestPermissions, ReviewFinding, ReviewRun, TypicalReviewDuration } from '@/types';
import { Link, router } from '@inertiajs/vue3';
import { Check, CircleCheck, FlagOff, Keyboard, Loader2, RotateCcw, SearchX, Sparkles, ThumbsDown, Wand2, X } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';
import FindingItem from './FindingItem.vue';
import ReviewRunStatus from './ReviewRunStatus.vue';
import RunReviewButton from './RunReviewButton.vue';
import { isDismissedFinding, isOpenFinding, pageVisit } from './utils';

/**
 * The AI findings for a pull request: the latest run's status, filters, bulk triage and the findings list.
 *
 * A finding is open while the code still has the problem and the user hasn't dismissed it ("Not useful" or "Not a
 * blocker"). That is what the tab, the "Open" filter and the lists of pull requests all count. The dismissed ones
 * stay in sight under the open ones, so dismissing a finding doesn't make it vanish.
 */
const props = defineProps<{
    pullRequest: PullRequest;
    findings: ReviewFinding[];
    reviewRuns: ReviewRun[];
    permissions: PullRequestPermissions;
    reviewPrompt: string;
    /** How long reviews usually take; null until enough have finished to say. */
    typicalReviewDuration?: TypicalReviewDuration | null;
}>();

const emit = defineEmits<{
    post: [finding: ReviewFinding];
    /** "Fix with Claude" for these findings. */
    fix: [findingIds: number[]];
}>();

type StatusFilter = 'open' | FindingStatus | 'resolved' | 'posted';
type SeverityFilter = 'all' | FindingSeverity;

const statusFilters: { value: StatusFilter; label: string; matches: (finding: ReviewFinding) => boolean }[] = [
    { value: 'open', label: 'Open', matches: isOpenFinding },
    { value: 'new', label: findingStatusLabels.new, matches: (finding) => !finding.is_resolved && finding.status === 'new' },
    { value: 'read', label: 'Read', matches: (finding) => !finding.is_resolved && finding.status === 'read' },
    { value: 'not_useful', label: 'Not useful', matches: (finding) => !finding.is_resolved && finding.status === 'not_useful' },
    { value: 'not_blocker', label: 'Not a blocker', matches: (finding) => !finding.is_resolved && finding.status === 'not_blocker' },
    { value: 'resolved', label: 'Resolved', matches: (finding) => finding.is_resolved },
    { value: 'posted', label: 'Posted', matches: (finding) => finding.is_posted },
];

const severities: FindingSeverity[] = ['critical', 'high', 'medium', 'low'];

const bulkActions: { status: FindingStatus; label: string; icon: typeof Check }[] = [
    { status: 'read', label: 'Mark read', icon: Check },
    { status: 'not_useful', label: 'Not useful', icon: ThumbsDown },
    { status: 'not_blocker', label: 'Not a blocker', icon: FlagOff },
    { status: 'new', label: 'Mark unread', icon: RotateCcw },
];

const statusFilter = ref<StatusFilter>('open');
const severityFilter = ref<SeverityFilter>('all');
const selectedIds = ref<number[]>([]);
const pendingIds = reactive(new Set<number>());
const bulkProcessing = ref(false);
const showShortcuts = ref(false);

const activeStatusFilter = computed(() => statusFilters.find((filter) => filter.value === statusFilter.value) ?? statusFilters[0]);

const statusCounts = computed(
    () =>
        Object.fromEntries(statusFilters.map((filter) => [filter.value, props.findings.filter(filter.matches).length])) as Record<
            StatusFilter,
            number
        >,
);

/**
 * A filter that would list nothing is left out, so the ones on screen are worth clicking. "Open" always stays, since
 * it is where the list starts, and so does the one in use.
 */
const visibleStatusFilters = computed(() =>
    statusFilters.filter((filter) => filter.value === 'open' || filter.value === statusFilter.value || statusCounts.value[filter.value] > 0),
);

const statusMatches = computed(() => props.findings.filter(activeStatusFilter.value.matches));

const severityCounts = computed(
    () =>
        Object.fromEntries(
            severities.map((severity) => [severity, statusMatches.value.filter((finding) => finding.severity === severity).length]),
        ) as Record<FindingSeverity, number>,
);

const visibleSeverities = computed(() => severities.filter((severity) => severityCounts.value[severity] > 0 || severityFilter.value === severity));
/** Picking a severity only helps when the list holds more than one of them. */
const showSeverityFilter = computed(() => severityFilter.value !== 'all' || visibleSeverities.value.length > 1);

function matchesSeverity(finding: ReviewFinding): boolean {
    return severityFilter.value === 'all' || finding.severity === severityFilter.value;
}

const visibleFindings = computed(() => statusMatches.value.filter(matchesSeverity));

/**
 * The findings the user dismissed, listed under the open ones: still there to read or to bring back, without being
 * counted as open or mixed in with what is left to do. The other filters list exactly what they name.
 */
const dismissedFindings = computed(() =>
    statusFilter.value === 'open'
        ? props.findings.filter((finding) => !finding.is_resolved && isDismissedFinding(finding) && matchesSeverity(finding))
        : [],
);

const listedFindings = computed(() => [...visibleFindings.value, ...dismissedFindings.value]);
const isDefaultView = computed(() => statusFilter.value === 'open' && severityFilter.value === 'all');

const latestRun = computed(() => props.reviewRuns[0] ?? null);
const isReviewRunning = computed(() => latestRun.value?.is_active === true);
/** Only a review that finished can have found nothing: one that failed or was cancelled didn't look. */
const hasCompletedRun = computed(() => props.reviewRuns.some((run) => run.status === 'completed'));

/** The failed run says what went wrong and offers another try, so "No AI review yet" under it would only repeat that. */
const showsOnlyFailure = computed(() => latestRun.value?.status === 'failed' && !hasCompletedRun.value && props.permissions.can_run_review);

const selectedVisibleIds = computed(() => selectedIds.value.filter((id) => listedFindings.value.some((finding) => finding.id === id)));

/**
 * "Select all" picks the findings the filter lists. The dismissed ones under the open findings are left to be picked
 * one by one, so marking everything as read doesn't quietly bring back what the user already dismissed.
 */
const selectAllState = computed<boolean | 'indeterminate'>(() => {
    if (selectedVisibleIds.value.length === 0) {
        return false;
    }

    return visibleFindings.value.length > 0 && visibleFindings.value.every((finding) => selectedIds.value.includes(finding.id))
        ? true
        : 'indeterminate';
});

/** Drop selected findings that are no longer on screen, so bulk actions only touch what the user sees. */
watch([listedFindings], () => {
    if (selectedIds.value.length !== selectedVisibleIds.value.length) {
        selectedIds.value = selectedVisibleIds.value;
    }
});

function isSelected(id: number): boolean {
    return selectedIds.value.includes(id);
}

function setSelected(id: number, selected: boolean): void {
    selectedIds.value = selected ? [...new Set([...selectedIds.value, id])] : selectedIds.value.filter((selectedId) => selectedId !== id);
}

function toggleSelectAll(): void {
    selectedIds.value =
        selectAllState.value === true ? [] : [...new Set([...selectedVisibleIds.value, ...visibleFindings.value.map((finding) => finding.id)])];
}

function updateStatus(finding: ReviewFinding, status: FindingStatus): void {
    pendingIds.add(finding.id);

    router.patch(
        route('findings.update', { finding: finding.id }),
        { status },
        // Alongside other requests, so triaging one finding after another never cuts the previous one off.
        pageVisit({ async: true, onFinish: () => pendingIds.delete(finding.id) }),
    );
}

function bulkUpdate(status: FindingStatus): void {
    if (selectedVisibleIds.value.length === 0) {
        return;
    }

    router.patch(
        route('pull-requests.findings.bulk-update', { pullRequest: props.pullRequest.id }),
        { finding_ids: selectedVisibleIds.value, status },
        pageVisit({
            onStart: () => (bulkProcessing.value = true),
            onFinish: () => (bulkProcessing.value = false),
            onSuccess: () => (selectedIds.value = []),
        }),
    );
}

function resetFilters(): void {
    statusFilter.value = 'open';
    severityFilter.value = 'all';
}
</script>

<template>
    <div class="space-y-4">
        <ReviewRunStatus
            :pull-request="pullRequest"
            :review-runs="reviewRuns"
            :can-run-review="permissions.can_run_review"
            :review-prompt="reviewPrompt"
            :typical-review-duration="typicalReviewDuration"
        />

        <template v-if="findings.length > 0">
            <!-- Status on the left and severity on the right, so the two rows of chips don't read as one. -->
            <div class="flex flex-wrap items-center justify-between gap-x-5 gap-y-2">
                <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filter by status">
                    <button
                        v-for="filter in visibleStatusFilters"
                        :key="filter.value"
                        type="button"
                        :class="filterChipClass(statusFilter === filter.value)"
                        :aria-pressed="statusFilter === filter.value"
                        :data-status-filter="filter.value"
                        @click="statusFilter = filter.value"
                    >
                        {{ filter.label }}
                        <span class="tabular-nums" :class="{ 'text-muted-foreground': statusFilter !== filter.value }">
                            {{ statusCounts[filter.value] }}
                        </span>
                    </button>
                </div>
                <div v-if="showSeverityFilter" class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filter by severity">
                    <button
                        type="button"
                        :class="filterChipClass(severityFilter === 'all')"
                        :aria-pressed="severityFilter === 'all'"
                        @click="severityFilter = 'all'"
                    >
                        Any severity
                    </button>
                    <button
                        v-for="severity in visibleSeverities"
                        :key="severity"
                        type="button"
                        :class="filterChipClass(severityFilter === severity)"
                        :aria-pressed="severityFilter === severity"
                        :data-severity-filter="severity"
                        @click="severityFilter = severityFilter === severity ? 'all' : severity"
                    >
                        {{ severityStyles[severity].label }}
                        <span class="tabular-nums" :class="{ 'text-muted-foreground': severityFilter !== severity }">
                            {{ severityCounts[severity] }}
                        </span>
                    </button>
                </div>
            </div>

            <div class="overflow-hidden rounded-lg border bg-card text-card-foreground">
                <div class="flex min-h-10 flex-wrap items-center gap-2 border-b bg-muted/40 px-3 py-1.5">
                    <Checkbox
                        class="size-4"
                        :checked="selectAllState"
                        :disabled="visibleFindings.length === 0"
                        :aria-label="dismissedFindings.length > 0 ? 'Select all open findings' : 'Select all visible findings'"
                        @update:checked="toggleSelectAll"
                    />

                    <template v-if="selectedVisibleIds.length > 0">
                        <span class="mr-1 text-xs font-medium">{{ selectedVisibleIds.length }} selected</span>
                        <Button
                            v-for="action in bulkActions"
                            :key="action.status"
                            variant="outline"
                            size="sm"
                            class="h-7 px-2.5 text-xs [&_svg]:size-3.5"
                            :disabled="bulkProcessing"
                            @click="bulkUpdate(action.status)"
                        >
                            <component :is="action.icon" />
                            {{ action.label }}
                        </Button>
                        <Button
                            v-if="permissions.can_change_code"
                            variant="outline"
                            size="sm"
                            class="h-7 px-2.5 text-xs [&_svg]:size-3.5"
                            @click="emit('fix', selectedVisibleIds)"
                        >
                            <Wand2 />
                            Fix with Claude
                        </Button>
                        <Loader2 v-if="bulkProcessing" class="size-4 animate-spin text-muted-foreground" />
                        <Button variant="ghost" size="sm" class="ml-auto h-7 px-2 text-xs [&_svg]:size-3.5" @click="selectedIds = []">
                            <X />
                            Clear
                        </Button>
                    </template>

                    <template v-else>
                        <span class="text-xs text-muted-foreground">
                            {{ visibleFindings.length }} finding{{ visibleFindings.length === 1 ? '' : 's' }}
                        </span>
                        <button
                            type="button"
                            class="ml-auto inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                            :aria-expanded="showShortcuts"
                            @click="showShortcuts = !showShortcuts"
                        >
                            <Keyboard class="size-3.5" />
                            Shortcuts
                        </button>
                    </template>
                </div>

                <p v-if="showShortcuts" class="border-b bg-muted/20 px-3 py-2 text-xs text-muted-foreground">
                    Focus a finding, then: <kbd class="font-mono text-foreground">j</kbd>/<kbd class="font-mono text-foreground">k</kbd> move ·
                    <kbd class="font-mono text-foreground">Enter</kbd> expand · <kbd class="font-mono text-foreground">r</kbd> read ·
                    <kbd class="font-mono text-foreground">u</kbd> not useful · <kbd class="font-mono text-foreground">b</kbd> not a blocker ·
                    <kbd class="font-mono text-foreground">n</kbd> mark unread · <kbd class="font-mono text-foreground">x</kbd> select ·
                    <kbd class="font-mono text-foreground">p</kbd> post to PR<template v-if="permissions.can_change_code">
                        · <kbd class="font-mono text-foreground">f</kbd> fix with Claude</template
                    >
                </p>

                <FindingItem
                    v-for="finding in visibleFindings"
                    :key="finding.id"
                    :finding="finding"
                    :selected="isSelected(finding.id)"
                    :busy="pendingIds.has(finding.id) || bulkProcessing"
                    :can-post-findings="permissions.can_post_findings"
                    :can-change-code="permissions.can_change_code"
                    @update:selected="(selected: boolean) => setSelected(finding.id, selected)"
                    @status="(status: FindingStatus) => updateStatus(finding, status)"
                    @post="emit('post', finding)"
                    @fix="emit('fix', [finding.id])"
                />

                <div
                    v-if="visibleFindings.length === 0"
                    class="flex flex-col items-center gap-2 px-6 py-10 text-center"
                    :class="{ 'border-b': dismissedFindings.length > 0 }"
                >
                    <template v-if="isDefaultView">
                        <CircleCheck class="size-6 text-muted-foreground/60" />
                        <p class="text-sm font-medium">No open findings</p>
                        <p class="max-w-md text-sm text-muted-foreground">Everything Claude found has been resolved or dismissed.</p>
                    </template>
                    <template v-else>
                        <SearchX class="size-6 text-muted-foreground/60" />
                        <p class="text-sm text-muted-foreground">No findings match these filters.</p>
                        <Button variant="outline" size="sm" @click="resetFilters">Show all open findings</Button>
                    </template>
                </div>

                <template v-if="dismissedFindings.length > 0">
                    <p class="border-b bg-muted/40 px-3 py-1.5 text-xs text-muted-foreground" data-dismissed-findings>
                        <span class="font-medium text-foreground">Dismissed {{ dismissedFindings.length }}</span>
                        · Not counted as open
                    </p>
                    <FindingItem
                        v-for="finding in dismissedFindings"
                        :key="finding.id"
                        :finding="finding"
                        :selected="isSelected(finding.id)"
                        :busy="pendingIds.has(finding.id) || bulkProcessing"
                        :can-post-findings="permissions.can_post_findings"
                        :can-change-code="permissions.can_change_code"
                        @update:selected="(selected: boolean) => setSelected(finding.id, selected)"
                        @status="(status: FindingStatus) => updateStatus(finding, status)"
                        @post="emit('post', finding)"
                        @fix="emit('fix', [finding.id])"
                    />
                </template>
            </div>
        </template>

        <div v-else-if="isReviewRunning" class="rounded-lg border border-dashed px-6 py-10 text-center text-sm text-muted-foreground">
            Findings will appear here as soon as Claude finishes.
        </div>

        <div v-else-if="!showsOnlyFailure" class="flex flex-col items-center gap-3 rounded-lg border border-dashed px-6 py-12 text-center">
            <Sparkles class="size-8 text-violet-500/70" />
            <div class="space-y-1">
                <p class="text-sm font-medium">{{ hasCompletedRun ? 'Claude found nothing to flag' : 'No AI review yet' }}</p>
                <p class="max-w-md text-sm text-muted-foreground">
                    {{
                        hasCompletedRun
                            ? 'Run the review again after new commits to re-check the changes.'
                            : 'Claude Code reviews the diff for bugs, security issues, duplication and missing tests. You decide what gets posted to GitHub.'
                    }}
                </p>
            </div>
            <RunReviewButton
                :pull-request-id="pullRequest.id"
                :review-prompt="reviewPrompt"
                :can-run-review="permissions.can_run_review"
                :has-runs="reviewRuns.length > 0"
                :is-running="isReviewRunning"
                :repository="pullRequest.repository"
                size="default"
            />
            <Link
                v-if="!permissions.can_run_review"
                :href="route('settings.claude')"
                class="text-sm font-medium underline underline-offset-4 hover:no-underline"
            >
                Connect Claude in Settings
            </Link>
        </div>
    </div>
</template>
