<script setup lang="ts">
import { formatCost } from '@/components/pull-request/utils';
import EmptyState from '@/components/pull-requests/EmptyState.vue';
import PeriodColumns from '@/components/stats/PeriodColumns.vue';
import StatTile from '@/components/stats/StatTile.vue';
import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatLongDuration } from '@/lib/pull-requests';
import { periodBuckets, tallyPerBucket } from '@/lib/stats';
import { filterChipClass } from '@/lib/utils';
import type { BreadcrumbItem, ClaudeUsageStats, ClaudeWorkKind, ReviewerStats } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { Bot, GitPullRequestArrow } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * Numbers and charts for a period of 7, 30 or 90 days: the review requests the user got and the reviews they
 * submitted, then how long Claude worked, what that cost and how useful its findings were, in total and per
 * repository. The server sends each event with its time, and the charts add them up per day in this computer's time
 * zone.
 */
const props = defineProps<{
    days: number;
    /** The periods on offer, in days. */
    periods: number[];
    /** When the period started. */
    since: string;
    reviewing: ReviewerStats;
    claude: ClaudeUsageStats;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Stats', href: route('stats.index') }];

const MINUTE_IN_MS = 60 * 1000;

const buckets = computed(() => periodBuckets(props.since, props.days));
const bucketName = computed(() => (props.days > 31 ? 'Week' : 'Day'));
const perBucket = computed(() => `per ${bucketName.value.toLowerCase()}`);

function plural(count: number, singular: string, pluralForm = `${singular}s`): string {
    return `${count} ${count === 1 ? singular : pluralForm}`;
}

/*
 * Your reviews
 */
const hasReviewing = computed(() => props.reviewing.totals.requests > 0 || props.reviewing.totals.reviews > 0);

const requestSeries = [{ label: 'Review requests', swatch: 'bg-primary' }];
const requestValues = computed(() =>
    tallyPerBucket(
        buckets.value,
        1,
        props.reviewing.requests.map((at) => ({ at, series: 0, value: 1 })),
    ),
);

/** Stacked in this order, bottom first: it keeps the two colours that look alike to some people apart. */
const reviewStates: { state: ReviewerStats['reviews'][number]['state']; label: string; swatch: string }[] = [
    { state: 'APPROVED', label: 'Approved', swatch: 'bg-emerald-600 dark:bg-emerald-500' },
    { state: 'COMMENTED', label: 'Commented', swatch: 'bg-sky-600 dark:bg-sky-500' },
    { state: 'CHANGES_REQUESTED', label: 'Changes requested', swatch: 'bg-amber-600' },
];
const reviewValues = computed(() =>
    tallyPerBucket(
        buckets.value,
        reviewStates.length,
        props.reviewing.reviews.map((review) => ({
            at: review.at,
            series: reviewStates.findIndex((entry) => entry.state === review.state),
            value: 1,
        })),
    ),
);

const formatCount = (value: number): string => String(value);

/*
 * Claude
 */
const hasClaudeWork = computed(() => props.claude.work.length > 0 || props.claude.totals.findings > 0);

const workKinds: { kind: ClaudeWorkKind; label: string; swatch: string }[] = [
    { kind: 'review', label: 'Reviews', swatch: 'bg-violet-600 dark:bg-violet-500' },
    { kind: 'question', label: 'Questions', swatch: 'bg-sky-600 dark:bg-sky-500' },
    { kind: 'change', label: 'Code changes', swatch: 'bg-amber-600' },
];

function workValues(measure: (work: ClaudeUsageStats['work'][number]) => number): number[][] {
    return tallyPerBucket(
        buckets.value,
        workKinds.length,
        props.claude.work.map((work) => ({ at: work.at, series: workKinds.findIndex((entry) => entry.kind === work.kind), value: measure(work) })),
    );
}

const timeValues = computed(() => workValues((work) => work.duration_ms / MINUTE_IN_MS));
const costValues = computed(() => workValues((work) => work.cost_usd));

const formatMinutes = (minutes: number): string => (minutes === 0 ? '0' : formatLongDuration(minutes * MINUTE_IN_MS));
const formatDollars = (dollars: number): string => (dollars === 0 ? '$0' : formatCost(dollars));

const costByKind = computed(() =>
    workKinds
        .filter((entry) => props.claude.totals.cost_by_kind[entry.kind] > 0)
        .map((entry) => `${entry.label} ${formatCost(props.claude.totals.cost_by_kind[entry.kind])}`)
        .join(' · '),
);

/** "13%" of the findings were marked as not useful; null without findings to judge. */
function notUsefulShare(findings: number, notUseful: number): string | null {
    return findings > 0 ? `${Math.round((notUseful / findings) * 100)}%` : null;
}

const mostExpensive = computed(() => Math.max(0, ...props.claude.repositories.map((repository) => repository.cost_usd)));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Stats" />

        <div class="mx-auto flex w-full max-w-(--breakpoint-2xl) flex-1 flex-col gap-8 p-4 lg:p-6">
            <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
                <div class="space-y-1 min-w-0 grow basis-96">
                    <h1 class="text-xl font-semibold tracking-tight">Stats</h1>
                    <p class="text-sm text-muted-foreground">Your reviewing and what Claude did for you over the last {{ days }} days.</p>
                </div>
                <nav class="flex flex-wrap items-center gap-1.5" aria-label="Period">
                    <Link
                        v-for="period in periods"
                        :key="period"
                        :href="route('stats.index', { days: period })"
                        :class="filterChipClass(period === days)"
                        :aria-current="period === days ? 'true' : undefined"
                        preserve-scroll
                    >
                        Last {{ period }} days
                    </Link>
                </nav>
            </div>

            <section class="space-y-3" aria-labelledby="stats-reviewing" data-stats-section="reviewing">
                <div class="space-y-0.5">
                    <h2 id="stats-reviewing" class="text-base font-semibold">Your reviews</h2>
                    <p class="text-sm text-muted-foreground">
                        Other people's pull requests you were asked to review, directly or through a team, and the reviews you submitted.
                    </p>
                </div>

                <div v-if="!hasReviewing" class="rounded-lg border border-dashed">
                    <EmptyState
                        :icon="GitPullRequestArrow"
                        :title="`No review requests or reviews in the last ${days} days`"
                        description="When someone asks for your review, or you review a pull request, it is counted here."
                    />
                </div>

                <template v-else>
                    <dl class="grid grid-cols-[repeat(auto-fit,minmax(7.5rem,1fr))] gap-2">
                        <StatTile
                            label="Asked to review"
                            :value="reviewing.totals.requests"
                            :hint="reviewing.totals.requests === 1 ? 'pull request' : 'pull requests'"
                            :is-empty="reviewing.totals.requests === 0"
                        />
                        <StatTile
                            label="Reviews submitted"
                            :value="reviewing.totals.reviews"
                            :hint="`${reviewing.totals.changes_requested} with changes requested · ${reviewing.totals.commented} with comments`"
                            :is-empty="reviewing.totals.reviews === 0"
                        />
                        <StatTile
                            label="Approved"
                            :value="reviewing.totals.approved"
                            :hint="reviewing.totals.approved === 1 ? 'pull request' : 'pull requests'"
                            :is-empty="reviewing.totals.approved === 0"
                        />
                        <StatTile
                            label="Typical time to review"
                            :value="
                                reviewing.totals.typical_time_to_review_ms === null
                                    ? '—'
                                    : formatLongDuration(reviewing.totals.typical_time_to_review_ms)
                            "
                            :hint="
                                reviewing.totals.typical_time_to_review_ms === null
                                    ? 'No review followed a request yet'
                                    : 'From the request to your review (median)'
                            "
                            :is-empty="reviewing.totals.typical_time_to_review_ms === null"
                        />
                    </dl>

                    <div class="grid gap-4 xl:grid-cols-2">
                        <PeriodColumns
                            :title="`Review requests ${perBucket}`"
                            description="When you, or one of your teams, were last asked to review each pull request."
                            :buckets="buckets"
                            :series="requestSeries"
                            :values="requestValues"
                            :format="formatCount"
                            :bucket-name="bucketName"
                        />
                        <PeriodColumns
                            :title="`Reviews you submitted ${perBucket}`"
                            description="Your latest review of each pull request, by what you decided."
                            :buckets="buckets"
                            :series="reviewStates"
                            :values="reviewValues"
                            :format="formatCount"
                            :bucket-name="bucketName"
                        />
                    </div>

                    <p class="text-xs text-muted-foreground">
                        {{ $page.props.name }} notes when you were asked to review as it syncs a pull request. Pull requests that were closed before
                        it started doing so count as reviews, but not as requests.
                    </p>
                </template>
            </section>

            <section class="space-y-3" aria-labelledby="stats-claude" data-stats-section="claude">
                <div class="space-y-0.5">
                    <h2 id="stats-claude" class="text-base font-semibold">Claude</h2>
                    <p class="text-sm text-muted-foreground">
                        AI reviews, questions about the code and Fix with Claude: the time they took and what they cost.
                    </p>
                </div>

                <div v-if="!hasClaudeWork" class="rounded-lg border border-dashed">
                    <EmptyState
                        :icon="Bot"
                        :title="`Claude did nothing in the last ${days} days`"
                        description="Run an AI review on a pull request, and its time, cost and findings show up here."
                    />
                </div>

                <template v-else>
                    <dl class="grid grid-cols-[repeat(auto-fit,minmax(7.5rem,1fr))] gap-2">
                        <StatTile
                            label="Reviews run"
                            :value="claude.totals.reviews"
                            :hint="`${plural(claude.totals.questions, 'question')} answered · ${plural(claude.totals.code_changes, 'code change')}`"
                            :is-empty="claude.totals.reviews === 0"
                        />
                        <StatTile
                            label="Time working"
                            :value="formatLongDuration(claude.totals.duration_ms)"
                            hint="Reviews, questions and code changes together"
                            :is-empty="claude.totals.duration_ms === 0"
                        />
                        <StatTile
                            label="Typical review"
                            :value="
                                claude.totals.typical_review_duration_ms === null ? '—' : formatLongDuration(claude.totals.typical_review_duration_ms)
                            "
                            :hint="
                                claude.totals.typical_review_duration_ms === null
                                    ? 'No review has finished yet'
                                    : 'How long a review takes (median, normally without ultracode)'
                            "
                            :is-empty="claude.totals.typical_review_duration_ms === null"
                        />
                        <StatTile
                            label="Cost"
                            :value="formatCost(claude.totals.cost_usd)"
                            :hint="costByKind || null"
                            :is-empty="claude.totals.cost_usd === 0"
                        />
                        <StatTile
                            label="Findings marked not useful"
                            :value="notUsefulShare(claude.totals.findings, claude.totals.not_useful_findings) ?? '—'"
                            :hint="
                                claude.totals.findings > 0
                                    ? `${claude.totals.not_useful_findings} of ${plural(claude.totals.findings, 'finding')}`
                                    : 'No findings yet'
                            "
                            :is-empty="claude.totals.findings === 0"
                        />
                    </dl>

                    <div class="grid gap-4 xl:grid-cols-2">
                        <PeriodColumns
                            :title="`Time Claude worked ${perBucket}`"
                            :buckets="buckets"
                            :series="workKinds"
                            :values="timeValues"
                            :format="formatMinutes"
                            :bucket-name="bucketName"
                        />
                        <PeriodColumns
                            :title="`Cost ${perBucket}`"
                            :buckets="buckets"
                            :series="workKinds"
                            :values="costValues"
                            :format="formatDollars"
                            :bucket-name="bucketName"
                        />
                    </div>

                    <p class="text-xs text-muted-foreground">
                        Costs are what Claude Code reported for each run, in US dollars. With a Claude subscription they show what the same work would
                        cost through the API, not what you were charged.
                    </p>

                    <div v-if="claude.repositories.length > 0" class="space-y-2 pt-2">
                        <h3 class="text-sm font-medium">By repository</h3>
                        <div class="overflow-x-auto rounded-lg border bg-card text-card-foreground shadow-xs">
                            <table class="w-full min-w-xl table-fixed text-sm" data-stats-repositories>
                                <thead class="bg-muted/40 text-xs text-muted-foreground">
                                    <tr>
                                        <th scope="col" class="px-4 py-2 text-left font-medium">Repository</th>
                                        <th scope="col" class="w-20 px-3 py-2 text-right font-medium">Reviews</th>
                                        <th scope="col" class="hidden w-32 px-3 py-2 text-right font-medium xl:table-cell">Typical review</th>
                                        <th scope="col" class="w-24 px-3 py-2 text-right font-medium">Time</th>
                                        <th scope="col" class="w-20 px-3 py-2 text-left font-medium xl:w-44">Cost</th>
                                        <th scope="col" class="w-28 px-4 py-2 text-right font-medium">Not useful</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="repository in claude.repositories" :key="repository.id">
                                        <th scope="row" class="px-4 py-2 text-left font-normal">
                                            <span class="flex min-w-0 items-center gap-2">
                                                <Link
                                                    :href="route('repositories.show', { repository: repository.id })"
                                                    class="truncate rounded-sm font-medium hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                                                    :title="repository.full_name"
                                                >
                                                    {{ repository.full_name }}
                                                </Link>
                                                <Badge
                                                    v-if="repository.has_custom_review_prompt"
                                                    variant="outline"
                                                    class="shrink-0 text-muted-foreground"
                                                    title="Reviews of this repository use its own prompt"
                                                >
                                                    Own prompt
                                                </Badge>
                                            </span>
                                        </th>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ repository.reviews }}</td>
                                        <td class="hidden px-3 py-2 text-right tabular-nums xl:table-cell">
                                            {{
                                                repository.typical_review_duration_ms === null
                                                    ? '—'
                                                    : formatLongDuration(repository.typical_review_duration_ms)
                                            }}
                                        </td>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ formatLongDuration(repository.duration_ms) }}</td>
                                        <td class="px-3 py-2">
                                            <span class="flex items-center gap-2">
                                                <span class="w-14 shrink-0 tabular-nums">{{ formatCost(repository.cost_usd) }}</span>
                                                <span
                                                    class="hidden h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-muted xl:block"
                                                    aria-hidden="true"
                                                >
                                                    <span
                                                        class="block h-full rounded-full bg-primary"
                                                        :style="{
                                                            width: mostExpensive > 0 ? `${(repository.cost_usd / mostExpensive) * 100}%` : '0%',
                                                        }"
                                                    />
                                                </span>
                                            </span>
                                        </td>
                                        <td class="px-4 py-2 text-right tabular-nums">
                                            <template v-if="repository.findings > 0">
                                                {{ repository.not_useful_findings }} of {{ repository.findings }}
                                            </template>
                                            <span v-else class="text-muted-foreground">—</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </section>
        </div>
    </AppLayout>
</template>
