<script setup lang="ts">
import type { RevealTarget } from '@/components/pull-request/code-questions';
import CodeChangesPanel from '@/components/pull-request/CodeChangesPanel.vue';
import ConversationPanel from '@/components/pull-request/ConversationPanel.vue';
import FilesChangedPanel from '@/components/pull-request/FilesChangedPanel.vue';
import FindingsPanel from '@/components/pull-request/FindingsPanel.vue';
import FixWithClaudeDialog from '@/components/pull-request/FixWithClaudeDialog.vue';
import GithubMarkdown from '@/components/pull-request/GithubMarkdown.vue';
import { usePageView } from '@/components/pull-request/page-view';
import PostFindingDialog from '@/components/pull-request/PostFindingDialog.vue';
import PullRequestHeader from '@/components/pull-request/PullRequestHeader.vue';
import PullRequestStickyBar from '@/components/pull-request/PullRequestStickyBar.vue';
import QuestionsPanel from '@/components/pull-request/QuestionsPanel.vue';
import ReviewRunHistory from '@/components/pull-request/ReviewRunHistory.vue';
import SubmitReviewDialog from '@/components/pull-request/SubmitReviewDialog.vue';
import {
    codeChangeStatusStyles,
    isOpenFinding,
    isReviewOutOfDate,
    latestCompletedReviewRun,
    refreshConversation,
    showRefreshedPullRequest,
    type CodeChangeDraft,
} from '@/components/pull-request/utils';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { isLocking } from '@/composables/useDraft';
import AppLayout from '@/layouts/AppLayout.vue';
import type {
    BreadcrumbItem,
    CodeChange,
    CodeQuestion,
    PendingReviewComment,
    PullRequest,
    PullRequestConversation,
    PullRequestFiles,
    PullRequestPermissions,
    ReplyDraft,
    ReviewFinding,
    ReviewRun,
    SubmitReviewEvent,
    TypicalReviewDuration,
} from '@/types';
import { Deferred, Head, router, usePage, usePoll } from '@inertiajs/vue3';
import { useIntersectionObserver, useResizeObserver, useScroll } from '@vueuse/core';
import { Clock, FileDiff, FileText, History, Loader2, MessageSquareCode, MessagesSquare, Sparkles, Wand2 } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps<{
    pullRequest: PullRequest;
    bodyHtml: string | null;
    findings: ReviewFinding[];
    reviewRuns: ReviewRun[];
    replyDrafts: ReplyDraft[];
    /** Questions about highlighted code, oldest first. */
    codeQuestions: CodeQuestion[];
    /** "Fix with Claude" attempts, latest first (discarded ones left out). */
    codeChanges: CodeChange[];
    /** Comments on lines added to the review, posted when it's submitted. */
    pendingComments: PendingReviewComment[];
    reviewPrompt: string;
    /** How long AI reviews usually take, to set expectations while one is queued or running; null until enough have finished. */
    typicalReviewDuration: TypicalReviewDuration | null;
    permissions: PullRequestPermissions;
    /** Deferred: read live from GitHub after the page renders, which also refreshes the pull request. */
    conversation?: PullRequestConversation;
    /** Optional: the changed files and their diffs, read live from GitHub the first time the Files changed tab opens. */
    files?: PullRequestFiles;
}>();

const breadcrumbs = computed<BreadcrumbItem[]>(() => {
    const repository = props.pullRequest.repository;
    const items: BreadcrumbItem[] = [{ title: 'Repositories', href: route('repositories.index') }];

    if (repository) {
        items.push({ title: repository.full_name, href: route('repositories.show', { repository: repository.id }) });
    }

    items.push({ title: `#${props.pullRequest.number}`, href: route('pull-requests.show', { pullRequest: props.pullRequest.id }) });

    return items;
});

/** Once the header has scrolled off the top, a one-line version of it stays in sight. */
const header = ref<HTMLElement | null>(null);
const isHeaderScrolledAway = ref(false);

useIntersectionObserver(header, (entries) => {
    const entry = entries[entries.length - 1];

    isHeaderScrolledAway.value = !entry.isIntersecting && entry.boundingClientRect.top < 0;
});

const tabs = ['findings', 'files', 'questions', 'changes', 'conversation', 'description', 'history'];

/** Alerts link straight to a tab, e.g. ?tab=conversation for a new comment. */
const requestedTab = new URL(usePage().url, window.location.origin).searchParams.get('tab');
const firstTab = requestedTab !== null && tabs.includes(requestedTab) ? requestedTab : 'findings';

const view = usePageView(props.pullRequest.id);
const activeTab = computed({ get: () => view.tab ?? firstTab, set: (tab) => (view.tab = tab) });

/** Unlocking the app brings the user back to the tab and dialog they were on. Any other visit starts afresh. */
onBeforeUnmount(() => {
    if (!isLocking()) {
        view.tab = null;
        view.dialog = null;
    }
});

/** In a narrow window the tabs scroll sideways; the edges fade where more tabs are hidden, so they can be found. */
const tabScroller = ref<HTMLElement | null>(null);
const { arrivedState: tabScrollEdges, measure: measureTabScroll } = useScroll(tabScroller);

/** Scrolls the row, never the page, until the chosen tab is clear of the faded edges. */
function revealActiveTab(): void {
    const row = tabScroller.value;
    const tab = row?.querySelectorAll<HTMLElement>('[role="tab"]')[tabs.indexOf(activeTab.value)];

    if (row && tab) {
        const { left, width } = tab.getBoundingClientRect();
        const rowBox = row.getBoundingClientRect();

        row.scrollLeft += left + width / 2 - (rowBox.left + rowBox.width / 2);
    }
}

/** The row grows when a count arrives, such as the conversation's, so both it and its frame are watched. */
const tabRow = computed(() => (tabScroller.value?.firstElementChild ?? null) as HTMLElement | null);

useResizeObserver([tabScroller, tabRow], () => {
    revealActiveTab();
    measureTabScroll();
});
watch(activeTab, revealActiveTab, { flush: 'post' });

const tabScrollerMask = computed(() => {
    const start = tabScrollEdges.left ? 'black' : 'transparent';
    const end = tabScrollEdges.right ? 'black' : 'transparent';

    return { maskImage: `linear-gradient(to right, ${start}, black 2rem, black calc(100% - 2rem), ${end})` };
});

/*
 * Diffs can be large, so they are only fetched from GitHub once the Files changed tab is opened. A full page reload
 * (e.g. after syncing with GitHub) leaves them out again, so they are fetched again while the tab is open.
 */
const loadingFiles = ref(false);

watch(
    [activeTab, () => props.files],
    ([tab, files]) => {
        if (tab !== 'files' || files || loadingFiles.value) {
            return;
        }

        loadingFiles.value = true;
        router.reload({ only: ['files'], onFinish: () => (loadingFiles.value = false) });
    },
    { immediate: true },
);

/** Counted the way the lists of pull requests count them: a finding the user dismissed is no longer open. */
const openFindingsCount = computed(() => props.findings.filter(isOpenFinding).length);
const isReviewRunning = computed(() => props.reviewRuns.some((run) => run.is_active));
/** Reviewing is the next thing to do: nothing has been reviewed yet, or commits were pushed after the last review. */
const isReviewNeeded = computed(() => latestCompletedReviewRun(props.reviewRuns) === null || isReviewOutOfDate(props.pullRequest, props.reviewRuns));
const isAnsweringQuestion = computed(() => props.codeQuestions.some((question) => question.is_active));
const isChangingCode = computed(() => props.codeChanges.some((change) => change.is_active));
const hasActiveWork = computed(
    () => isReviewRunning.value || isAnsweringQuestion.value || isChangingCode.value || props.replyDrafts.some((draft) => draft.is_active),
);

const latestCodeChange = computed(() => props.codeChanges[0] ?? null);
/** Show the latest change above the tabs while Claude works on it or it waits for review. */
const codeChangeNeedsAttention = computed(
    () => latestCodeChange.value !== null && (latestCodeChange.value.is_active || latestCodeChange.value.status === 'ready'),
);

/** The files on screen. When reading newer ones fails, the last ones that loaded stay, with the reason above them. */
const shownFiles = computed<PullRequestFiles | undefined>((previous) =>
    props.files?.error && previous?.files.length ? { ...previous, error: props.files.error } : props.files,
);

const filesCount = computed(() => shownFiles.value?.files.length || props.pullRequest.changed_files);
const questionThreadCount = computed(() => props.codeQuestions.filter((question) => question.parent_id === null).length);

function countConversation({ threads, comments, reviews }: PullRequestConversation): number {
    return threads.length + comments.length + reviews.length;
}

/** The conversation on screen, which stays like the files do when reading a newer one fails. */
const shownConversation = computed<PullRequestConversation | undefined>((previous) =>
    props.conversation?.error && previous && countConversation(previous) > 0 ? { ...previous, error: props.conversation.error } : props.conversation,
);

const conversationCount = computed(() => (shownConversation.value ? countConversation(shownConversation.value) : null));
const unresolvedThreadCount = computed(() => shownConversation.value?.threads.filter((thread) => !thread.is_resolved).length ?? 0);

/*
 * Poll while Claude is reviewing, drafting a reply, answering a question or changing code, so results show up without a refresh.
 */
const { start: startPolling, stop: stopPolling } = usePoll(
    3000,
    { only: ['reviewRuns', 'findings', 'pullRequest', 'replyDrafts', 'codeQuestions', 'codeChanges', 'claudeActivity'] },
    { autoStart: false },
);

watch(hasActiveWork, (isActive) => (isActive ? startPolling() : stopPolling()), { immediate: true });

/*
 * The conversation arrives after the rest of the page when it had to be read from GitHub.
 */
watch(
    () => props.conversation,
    (conversation, previous) => {
        if (conversation && !previous) {
            showRefreshedPullRequest();
        }
    },
);

/*
 * A sync found new commits or comments: read the diff and the conversation on screen again, in place.
 */
watch(
    () => props.pullRequest.head_sha,
    (headSha) => {
        if (props.files && props.files.head_sha !== headSha) {
            router.reload({ only: ['files'] });
        }
    },
);

watch(
    () => props.pullRequest.updated_at,
    () => {
        if (props.conversation && !props.pullRequest.is_conversation_current) {
            refreshConversation(props.pullRequest.id);
        }
    },
);

/*
 * The diff comes straight from GitHub, so it can have commits PRism hasn't synced yet. Reading the conversation reads
 * the pull request too, which brings the rest of the page up to the same commit.
 */
watch(
    () => props.files?.head_sha,
    (headSha) => {
        if (headSha && headSha !== props.pullRequest.head_sha) {
            refreshConversation(props.pullRequest.id);
        }
    },
);

/*
 * Once Claude's changes are pushed, the pull request on GitHub has new commits: re-read it, which reads the diff again too.
 */
watch(latestCodeChange, (latest, previous) => {
    if (latest && previous && latest.id === previous.id && previous.status === 'pushing' && latest.status === 'pushed') {
        refreshConversation(props.pullRequest.id);
    }
});

/*
 * "Fix with Claude"
 */
const fixStart = ref<CodeChangeDraft>({});

function openFixDialog(start: CodeChangeDraft = {}): void {
    fixStart.value = start;
    view.dialog = 'fix';
}

function retryCodeChange(change: CodeChange): void {
    openFixDialog({ instructions: change.instructions, findingIds: change.finding_ids, comments: change.comments, target: change.target });
}

const reviewEvent = ref<SubmitReviewEvent>('COMMENT');

function openReviewDialog(event: SubmitReviewEvent): void {
    reviewEvent.value = event;
    view.dialog = 'review';
}

/*
 * "Show in diff" from the Questions tab.
 */
const revealTarget = ref<RevealTarget | null>(null);

function showQuestionInDiff(question: CodeQuestion): void {
    activeTab.value = 'files';
    revealTarget.value = { path: question.path, side: question.side, line: question.end_line, nonce: Date.now() };
}

const findingToPost = computed(() => props.findings.find((finding) => finding.id === view.findingId) ?? null);

function openPostDialog(finding: ReviewFinding): void {
    view.findingId = finding.id;
    view.dialog = 'post-finding';
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`${pullRequest.title} · #${pullRequest.number}`" />

        <!-- One element, so the bar can stick for the whole length of the page. -->
        <div class="[--pull-request-bar-height:3rem]">
            <PullRequestStickyBar :pull-request="pullRequest" :visible="isHeaderScrolledAway" @review="openReviewDialog('COMMENT')" />

            <div
                class="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-6 md:px-6 [@media(max-height:50rem)]:gap-4 [@media(max-height:50rem)]:py-4"
            >
                <div ref="header">
                    <PullRequestHeader
                        :pull-request="pullRequest"
                        :permissions="permissions"
                        :review-prompt="reviewPrompt"
                        :has-runs="reviewRuns.length > 0"
                        :is-review-running="isReviewRunning"
                        :is-review-needed="isReviewNeeded"
                        :is-changing-code="isChangingCode"
                        @review="openReviewDialog"
                        @fix="openFixDialog()"
                    />
                </div>

                <div
                    v-if="codeChangeNeedsAttention && latestCodeChange && activeTab !== 'changes'"
                    class="flex flex-wrap items-center gap-3 rounded-lg border border-violet-300 bg-violet-50 px-4 py-2.5 text-sm text-violet-950 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-100"
                    role="status"
                >
                    <Loader2 v-if="latestCodeChange.is_active" class="size-4 shrink-0 animate-spin text-violet-500" />
                    <Wand2 v-else class="size-4 shrink-0 text-violet-500" />
                    <span class="font-medium">
                        <template v-if="latestCodeChange.status === 'pushing'">Pushing Claude's changes…</template>
                        <template v-else-if="latestCodeChange.is_active">Claude is changing the code…</template>
                        <template v-else>Claude's changes are ready to review</template>
                    </span>
                    <span v-if="latestCodeChange.status === 'ready'" class="font-mono text-xs opacity-75">
                        +{{ latestCodeChange.additions }} −{{ latestCodeChange.deletions }} in {{ latestCodeChange.files_changed }} file{{
                            latestCodeChange.files_changed === 1 ? '' : 's'
                        }}
                    </span>
                    <Button size="sm" variant="outline" class="ml-auto h-7 bg-transparent text-xs" @click="activeTab = 'changes'">
                        {{ latestCodeChange.status === 'ready' ? 'Review changes' : 'View progress' }}
                    </Button>
                </div>

                <div
                    v-if="pendingComments.length > 0"
                    class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-dashed border-primary/50 bg-primary/5 px-4 py-2.5 text-sm"
                    role="status"
                >
                    <Clock class="size-4 shrink-0 text-primary" />
                    <span class="font-medium">
                        {{ pendingComments.length }} comment{{ pendingComments.length === 1 ? '' : 's' }} waiting in your review
                    </span>
                    <span class="hidden text-xs text-muted-foreground xl:inline">
                        {{ pendingComments.length === 1 ? "It's" : "They're" }} posted to GitHub when you submit the review.
                    </span>
                    <Button size="sm" class="ml-auto h-7 text-xs" @click="openReviewDialog('COMMENT')"> Finish your review </Button>
                </div>

                <Tabs v-model="activeTab" class="min-w-0">
                    <div ref="tabScroller" class="-mx-4 overflow-x-auto px-4 md:mx-0 md:px-0" :style="tabScrollerMask">
                        <TabsList class="*:gap-1 *:px-2.5">
                            <TabsTrigger value="findings">
                                <Loader2 v-if="isReviewRunning" class="size-3.5 animate-spin text-violet-500" />
                                <Sparkles v-else class="size-3.5" />
                                AI findings
                                <span class="text-muted-foreground tabular-nums">({{ openFindingsCount }} open)</span>
                            </TabsTrigger>
                            <TabsTrigger value="files">
                                <FileDiff class="size-3.5" />
                                Files changed
                                <span class="text-muted-foreground tabular-nums">({{ filesCount }})</span>
                            </TabsTrigger>
                            <TabsTrigger value="questions">
                                <Loader2 v-if="isAnsweringQuestion" class="size-3.5 animate-spin text-violet-500" />
                                <MessageSquareCode v-else class="size-3.5" />
                                Questions
                                <span class="text-muted-foreground tabular-nums">({{ questionThreadCount }})</span>
                            </TabsTrigger>
                            <TabsTrigger value="changes">
                                <Loader2 v-if="isChangingCode" class="size-3.5 animate-spin text-violet-500" />
                                <Wand2 v-else class="size-3.5" />
                                Claude's changes
                                <span class="text-muted-foreground tabular-nums">({{ codeChanges.length }})</span>
                                <span
                                    v-if="latestCodeChange?.status === 'ready'"
                                    class="size-1.5 rounded-full bg-amber-500"
                                    :title="codeChangeStatusStyles.ready.label"
                                />
                            </TabsTrigger>
                            <TabsTrigger value="conversation">
                                <MessagesSquare class="size-3.5" />
                                Conversation
                                <Loader2 v-if="conversationCount === null" class="size-3 animate-spin text-muted-foreground" />
                                <span v-else class="text-muted-foreground tabular-nums">({{ conversationCount }})</span>
                                <span
                                    v-if="unresolvedThreadCount > 0"
                                    class="size-1.5 rounded-full bg-amber-500"
                                    :title="`${unresolvedThreadCount} unresolved thread${unresolvedThreadCount === 1 ? '' : 's'}`"
                                />
                            </TabsTrigger>
                            <TabsTrigger value="description">
                                <FileText class="size-3.5" />
                                Description
                            </TabsTrigger>
                            <TabsTrigger value="history">
                                <History class="size-3.5" />
                                Review history
                                <span v-if="reviewRuns.length" class="text-muted-foreground tabular-nums">({{ reviewRuns.length }})</span>
                            </TabsTrigger>
                        </TabsList>
                    </div>

                    <TabsContent value="findings">
                        <FindingsPanel
                            :pull-request="pullRequest"
                            :findings="findings"
                            :review-runs="reviewRuns"
                            :permissions="permissions"
                            :review-prompt="reviewPrompt"
                            :typical-review-duration="typicalReviewDuration"
                            @post="openPostDialog"
                            @fix="(findingIds: number[]) => openFixDialog({ findingIds })"
                        />
                    </TabsContent>

                    <TabsContent value="files" force-mount>
                        <FilesChangedPanel
                            v-if="shownFiles"
                            :files="shownFiles"
                            :pull-request="pullRequest"
                            :code-questions="codeQuestions"
                            :review-threads="shownConversation?.threads ?? []"
                            :findings="findings"
                            :pending-comments="pendingComments"
                            :reply-drafts="replyDrafts"
                            :permissions="permissions"
                            :is-active="activeTab === 'files'"
                            :reveal-target="revealTarget"
                        />
                        <template v-else>
                            <div class="space-y-3" aria-busy="true" aria-label="Loading the changed files from GitHub">
                                <div class="flex items-center gap-2 text-sm text-muted-foreground">
                                    <Loader2 class="size-4 animate-spin" />
                                    Loading the changed files from GitHub…
                                </div>
                                <Skeleton class="h-11 w-full rounded-lg" />
                                <div v-for="block in 3" :key="block" class="overflow-hidden rounded-lg border">
                                    <div class="flex items-center gap-3 border-b px-3 py-2.5">
                                        <Skeleton class="h-3 w-64" />
                                        <Skeleton class="ml-auto h-5 w-16" />
                                    </div>
                                    <div class="space-y-2 p-3">
                                        <Skeleton v-for="row in 5" :key="row" class="h-3" :class="row % 2 ? 'w-3/4' : 'w-1/2'" />
                                    </div>
                                </div>
                            </div>
                        </template>
                    </TabsContent>

                    <!-- Kept while other tabs are open, so a half-written follow-up isn't lost by looking something up in the diff. -->
                    <TabsContent value="questions" force-mount>
                        <QuestionsPanel
                            :code-questions="codeQuestions"
                            :pull-request="pullRequest"
                            :can-ask="permissions.can_run_review"
                            :files="shownFiles?.files ?? null"
                            @show-in-diff="showQuestionInDiff"
                        />
                    </TabsContent>

                    <TabsContent value="changes">
                        <CodeChangesPanel
                            :code-changes="codeChanges"
                            :pull-request="pullRequest"
                            :permissions="permissions"
                            @fix="openFixDialog()"
                            @retry="retryCodeChange"
                        />
                    </TabsContent>

                    <TabsContent value="conversation" force-mount>
                        <Deferred data="conversation">
                            <template #fallback>
                                <div class="space-y-6" aria-busy="true" aria-label="Loading the conversation from GitHub">
                                    <div class="flex items-center gap-2 text-sm text-muted-foreground">
                                        <Loader2 class="size-4 animate-spin" />
                                        Loading the conversation from GitHub…
                                    </div>
                                    <div v-for="block in 3" :key="block" class="space-y-3 rounded-lg border p-4">
                                        <div class="flex items-center gap-3">
                                            <Skeleton class="size-6 rounded-full" />
                                            <Skeleton class="h-3 w-32" />
                                            <Skeleton class="h-3 w-16" />
                                        </div>
                                        <Skeleton class="h-3 w-full" />
                                        <Skeleton class="h-3 w-4/5" />
                                        <Skeleton v-if="block === 2" class="h-20 w-full" />
                                    </div>
                                </div>
                            </template>

                            <ConversationPanel
                                v-if="shownConversation"
                                :conversation="shownConversation"
                                :pull-request="pullRequest"
                                :permissions="permissions"
                                :reply-drafts="replyDrafts"
                            />
                        </Deferred>
                    </TabsContent>

                    <TabsContent value="description">
                        <div class="rounded-lg border bg-card px-5 py-4 text-card-foreground">
                            <GithubMarkdown v-if="bodyHtml" :html="bodyHtml" />
                            <p v-else class="text-sm text-muted-foreground italic">No description provided.</p>
                        </div>
                    </TabsContent>

                    <TabsContent value="history">
                        <ReviewRunHistory :review-runs="reviewRuns" />
                    </TabsContent>
                </Tabs>
            </div>
        </div>

        <SubmitReviewDialog
            :pull-request="pullRequest"
            :findings="findings"
            :pending-comments="pendingComments"
            :permissions="permissions"
            :initial-event="reviewEvent"
            :head-sha="shownFiles?.head_sha ?? pullRequest.head_sha"
        />

        <PostFindingDialog :pull-request-id="pullRequest.id" :finding="findingToPost" />

        <FixWithClaudeDialog
            :pull-request="pullRequest"
            :findings="findings"
            :conversation="shownConversation"
            :permissions="permissions"
            :start="fixStart"
        />
    </AppLayout>
</template>
