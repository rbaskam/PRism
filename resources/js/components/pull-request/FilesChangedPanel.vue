<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { sendJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import type {
    CodeQuestion,
    PendingReviewComment,
    PullRequest,
    PullRequestFile,
    PullRequestFiles,
    PullRequestPermissions,
    ReplyDraft,
    ReviewFinding,
    ReviewThread,
} from '@/types';
import { router } from '@inertiajs/vue3';
import { useElementBounding, useEventListener, useStorage } from '@vueuse/core';
import {
    AlertTriangle,
    Check,
    ChevronsDownUp,
    ChevronsUpDown,
    Columns2,
    Info,
    ListTree,
    Loader2,
    MessageSquareCode,
    MessageSquarePlus,
    RotateCcw,
    Rows2,
    Search,
    Sparkles,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, reactive, ref, useTemplateRef, watch } from 'vue';
import { groupQuestionThreads, threadsByPath, type QuestionThread, type RevealTarget } from './code-questions';
import DiffFile from './DiffFile.vue';
import FilePath from './FilePath.vue';
import { useLineDraft, type LineBox } from './line-draft';
import PendingCommentCard from './PendingCommentCard.vue';
import { isOpenFinding, isTyping } from './utils';

/**
 * The pull request's changed files, GitHub style: mark files as viewed, filter them, and select lines to comment on
 * or ask Claude about.
 */
const props = defineProps<{
    files: PullRequestFiles;
    pullRequest: PullRequest;
    codeQuestions: CodeQuestion[];
    /** GitHub review threads, from the conversation once it has loaded. */
    reviewThreads: ReviewThread[];
    /** AI findings, shown under the lines they are about. */
    findings: ReviewFinding[];
    /** The user's comments waiting to be posted with their review. */
    pendingComments: PendingReviewComment[];
    replyDrafts: ReplyDraft[];
    permissions: PullRequestPermissions;
    /** Whether the Files changed tab is showing, so keyboard shortcuts only apply there. */
    isActive: boolean;
    revealTarget: RevealTarget | null;
}>();

const NO_THREADS: QuestionThread[] = [];
const NO_REVIEW_THREADS: ReviewThread[] = [];
const NO_FINDINGS: ReviewFinding[] = [];
const NO_PENDING_COMMENTS: PendingReviewComment[] = [];

const viewed = reactive<Record<string, boolean>>({});
const changedSinceViewed = reactive<Record<string, boolean>>({});
const expanded = reactive<Record<string, boolean>>({});
const diffRequested = reactive<Record<string, boolean>>({});
const forceRendered = reactive<Record<string, boolean>>({});

const filter = ref('');
/** One column (GitHub's unified view) or side by side, remembered on this computer. */
const layout = useStorage<'unified' | 'split'>('prism.diff-layout', 'unified');
const hideViewed = ref(false);
const showFileList = ref(props.files.files.length <= 15);
const viewedError = ref<string | null>(null);
const syncWarning = ref<string | null>(null);
const retrying = ref(false);

/** The lines the user selected and what they are writing about them. */
const { draft: lineDraft, isWriting, select, openBox, focusBox, closeBox, checkSelection, resume } = useLineDraft(props.pullRequest.id);

resume();

/**
 * Seed local state from the server whenever the file list is (re)loaded. A file that is the same as before stays open
 * or closed the way the user left it, with the lines they selected.
 */
watch(
    () => props.files,
    (files, previous) => {
        const before = new Map(previous?.files.map((file) => [file.path, file]));

        for (const file of files.files) {
            const known = before.get(file.path);

            if (!known || known.patch !== file.patch || viewed[file.path] !== file.is_viewed) {
                expanded[file.path] = !file.is_viewed;
            }

            viewed[file.path] = file.is_viewed;
            changedSinceViewed[file.path] = file.changed_since_viewed;
        }

        checkSelectedLines();
    },
    { immediate: true },
);

/** Without a list of files, e.g. while GitHub can't be reached, there's no telling whether the lines are still the same. */
function checkSelectedLines(): void {
    if (!props.files.error || props.files.files.length > 0) {
        checkSelection(props.files.files);
    }
}

const allFiles = computed(() => props.files.files);
const totalAdditions = computed(() => allFiles.value.reduce((total, file) => total + file.additions, 0));
const totalDeletions = computed(() => allFiles.value.reduce((total, file) => total + file.deletions, 0));
const viewedCount = computed(() => allFiles.value.filter((file) => viewed[file.path]).length);
const viewedPercentage = computed(() => (allFiles.value.length ? Math.round((viewedCount.value / allFiles.value.length) * 100) : 0));

/*
 * The toolbar with the viewed progress sticks to the top while scrolling, below the pull request's own bar
 * (PullRequestStickyBar). How far down it reaches is shared as a CSS variable so each file's sticky header, and any file
 * scrolled to, lines up just below it.
 */
const toolbar = useTemplateRef<HTMLElement>('toolbar');
const { height: toolbarHeight } = useElementBounding(toolbar);
const stickyOffset = computed(() => `calc(var(--pull-request-bar-height, 0px) + ${Math.ceil(toolbarHeight.value)}px)`);

const visibleFiles = computed(() => {
    const term = filter.value.trim().toLowerCase();

    return allFiles.value.filter(
        (file) =>
            (!hideViewed.value || !viewed[file.path]) &&
            (term === '' || file.path.toLowerCase().includes(term) || (file.previous_path?.toLowerCase().includes(term) ?? false)),
    );
});

const threads = computed(() => groupQuestionThreads(props.codeQuestions));
const threadsForPath = computed(() => threadsByPath(threads.value));

const pendingCommentsForPath = computed(() => {
    const byPath = new Map<string, PendingReviewComment[]>();

    for (const comment of props.pendingComments) {
        byPath.set(comment.path, [...(byPath.get(comment.path) ?? []), comment]);
    }

    return byPath;
});

/** Findings worth showing in the diff: the open ones. Resolved and dismissed ones stay in the AI findings tab. */
const findingsForPath = computed(() => {
    const byPath = new Map<string, ReviewFinding[]>();

    for (const finding of props.findings) {
        if (finding.path && isOpenFinding(finding)) {
            byPath.set(finding.path, [...(byPath.get(finding.path) ?? []), finding]);
        }
    }

    return byPath;
});
const reviewThreadsForPath = computed(() => {
    const byPath = new Map<string, ReviewThread[]>();

    for (const thread of props.reviewThreads) {
        byPath.set(thread.path, [...(byPath.get(thread.path) ?? []), thread]);
    }

    return byPath;
});
const paths = computed(() => new Set(allFiles.value.map((file) => file.path)));
const threadsOnRemovedFiles = computed(() => threads.value.filter((thread) => !paths.value.has(thread.root.path)).length);

/** They are still posted with the review, so they stay in sight. Without a list of files there's no telling. */
const pendingCommentsOnRemovedFiles = computed(() =>
    props.files.error && allFiles.value.length === 0 ? [] : props.pendingComments.filter((comment) => !paths.value.has(comment.path)),
);

function showAllFiles(): void {
    filter.value = '';
    hideViewed.value = false;
}

function setAllExpanded(value: boolean): void {
    for (const file of visibleFiles.value) {
        expanded[file.path] = value;
    }
}

function fileCard(path: string): HTMLElement | null {
    return document.querySelector<HTMLElement>(`[data-file-path="${CSS.escape(path)}"]`);
}

/** Make sure a file's diff is on the page, also when the file is filtered out, collapsed or not drawn yet. */
function showDiff(path: string): void {
    if (!visibleFiles.value.some((file) => file.path === path)) {
        showAllFiles();
    }

    expanded[path] = true;
    diffRequested[path] = true;
    forceRendered[path] = true;
}

/** The user comes back to lines they were writing about, e.g. after unlocking the app or when GitHub refused a comment. */
watch(
    () => lineDraft.selection,
    () => {
        checkSelectedLines();

        if (lineDraft.selection) {
            showDiff(lineDraft.selection.path);
        }
    },
    { immediate: true },
);

/** Whether the open box is on the page: its file isn't collapsed or filtered out. */
const isBoxShown = computed(() => {
    const path = lineDraft.selection?.path;

    return lineDraft.box !== null && path !== undefined && (expanded[path] ?? true) && visibleFiles.value.some((file) => file.path === path);
});

/**
 * Whether the user is writing about lines they can see. The box then stays there until they click another line number.
 * An empty one moves along with the selection, and so does one that isn't on the page.
 */
const isWritingInSight = computed(() => isWriting.value && isBoxShown.value);

/** The other layout draws the box again, and the lines around it move. */
watch(layout, () => {
    if (isBoxShown.value) {
        focusBox();
    }
});

/*
 * The file the user is on: the one they last moved to with a key or the file list, which is outlined, or the one they
 * last clicked in. The last files of a pull request can't scroll up to the toolbar, so there the scroll position doesn't
 * tell. Scrolling by hand lets go of it.
 */
const currentPath = ref<string | null>(null);
const isCurrentOutlined = ref(false);
let isScrollingToFile = false;

function setCurrent(path: string | null, isOutlined: boolean = false): void {
    currentPath.value = path;
    isCurrentOutlined.value = isOutlined;
}

function letGoOfCurrent(): void {
    const page = document.documentElement;

    if (page.scrollHeight > page.clientHeight) {
        setCurrent(null);
    }
}

function moveTo(file: PullRequestFile): void {
    setCurrent(file.path, true);
    isScrollingToFile = true;
    nextTick(() => fileCard(file.path)?.scrollIntoView({ block: 'start', behavior: 'smooth' }));
}

function jumpTo(file: PullRequestFile): void {
    expanded[file.path] = true;
    moveTo(file);
}

useEventListener(window, 'scrollend', () => (isScrollingToFile = false), { capture: true, passive: true });
useEventListener(window, ['wheel', 'touchmove'], letGoOfCurrent, { passive: true });
useEventListener(window, ['pointerdown', 'focusin'], (event: Event) => {
    const path = event.target instanceof Element ? event.target.closest<HTMLElement>('[data-file-path]')?.dataset.filePath : undefined;

    if (path !== currentPath.value && (path !== undefined || event.type === 'pointerdown')) {
        setCurrent(path ?? null);
    }
});

async function setViewed(file: PullRequestFile, value: boolean): Promise<void> {
    const previous = { viewed: viewed[file.path], expanded: expanded[file.path], changed: changedSinceViewed[file.path] };

    viewed[file.path] = value;
    expanded[file.path] = !value;
    viewedError.value = null;

    if (value) {
        changedSinceViewed[file.path] = false;

        if (lineDraft.selection?.path === file.path) {
            select(null);
        }

        showNextUnviewed(file);
    }

    try {
        const result = await sendJson<{ viewed: boolean; synced_to_github: boolean }>(
            'PUT',
            route('pull-requests.file-views.update', { pullRequest: props.pullRequest.id }),
            { path: file.path, viewed: value, file_sha: file.sha },
            'Could not update viewed state',
        );

        syncWarning.value = result.synced_to_github ? null : 'Saved in PRism, but the “Viewed” state on GitHub could not be updated.';
    } catch (error) {
        viewed[file.path] = previous.viewed;
        expanded[file.path] = previous.expanded;
        changedSinceViewed[file.path] = previous.changed;
        viewedError.value = error instanceof Error ? error.message : 'Could not update viewed state.';
    }
}

/**
 * After a file is marked viewed (and collapses), bring the next file that hasn't been viewed to the top, so a long
 * pull request can be reviewed file after file without scrolling. With nothing left after it, keep its header in view.
 */
function showNextUnviewed(file: PullRequestFile): void {
    const index = allFiles.value.findIndex((candidate) => candidate.path === file.path);
    const next = allFiles.value.slice(index + 1).find((candidate) => !viewed[candidate.path] && visibleFiles.value.includes(candidate));

    if (next) {
        jumpTo(next);

        return;
    }

    setCurrent(file.path, true);
    nextTick(() => {
        const card = fileCard(file.path);

        if (card && card.getBoundingClientRect().top < (toolbar.value?.getBoundingClientRect().bottom ?? 0)) {
            card.scrollIntoView({ block: 'start' });
        }
    });
}

function retry(): void {
    router.reload({
        only: ['files'],
        onStart: () => (retrying.value = true),
        onFinish: () => (retrying.value = false),
    });
}

/*
 * Line selection: one range at a time, in one file. An empty box moves along with it, and gets the cursor again when a
 * line number was clicked. With the arrow keys the user goes on choosing, and code selected with the mouse has to stay
 * selected, so it can be copied.
 */
function selectLine({ path, patch }: PullRequestFile, index: number, extend: boolean, withKeys: boolean): void {
    const current = lineDraft.selection;

    if (extend && current?.path === path) {
        select({ ...current, focus: index }, patch);
    } else if (current?.path === path && current.anchor === index && current.focus === index && lineDraft.box === null) {
        select(null);
    } else {
        select({ path, anchor: index, focus: index }, patch);
    }

    if (!withKeys) {
        focusBox();
    }
}

function selectRows({ path, patch }: PullRequestFile, fromIndex: number, toIndex: number): void {
    select({ path, anchor: fromIndex, focus: toIndex }, patch);
}

/** Asking Claude needs Claude connected. The comment box opens either way, and says when commenting is turned off. */
function openComposer(box: LineBox): void {
    if (lineDraft.selection && (box === 'comment' || props.permissions.can_run_review)) {
        openBox(box);
        showDiff(lineDraft.selection.path);
    }
}

/**
 * The file the user moved to, as long as it's in sight. Otherwise the one whose header is at the top of the list, or -1
 * when the list hasn't been scrolled to yet.
 */
function currentFileIndex(): number {
    // A file scrolled to sits just below the toolbar, which itself sits below the pull request's bar.
    const toolbarBottom = toolbar.value?.getBoundingClientRect().bottom ?? 0;
    const movedTo = visibleFiles.value.findIndex((file) => file.path === currentPath.value);
    let current = -1;

    if (movedTo !== -1) {
        const card = fileCard(visibleFiles.value[movedTo].path)?.getBoundingClientRect();

        if (isScrollingToFile || (card && card.bottom > toolbarBottom && card.top < window.innerHeight)) {
            return movedTo;
        }
    }

    visibleFiles.value.forEach((file, index) => {
        const top = fileCard(file.path)?.getBoundingClientRect().top;

        if (top !== undefined && top <= toolbarBottom + 16) {
            current = index;
        }
    });

    return current;
}

/** j and k move to the next and previous file, like the findings list. */
function moveToFile(step: 1 | -1): void {
    const files = visibleFiles.value;
    const target = files[Math.min(files.length - 1, Math.max(0, currentFileIndex() + step))];

    if (target) {
        jumpTo(target);
    }
}

/** v marks the file the user is on as viewed (or not), which moves on to the next file. */
function toggleCurrentViewed(): void {
    const file = visibleFiles.value[Math.max(0, currentFileIndex())];

    if (file) {
        setViewed(file, !viewed[file.path]);
    }
}

const SCROLL_KEYS = ['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End', ' '];

/** Whether the key scrolls the page. On a button, the space bar presses it instead. */
function isScrollKey({ key, target }: KeyboardEvent): boolean {
    return SCROLL_KEYS.includes(key) && !(key === ' ' && target instanceof Element && target.closest('button, summary'));
}

useEventListener(document, 'keydown', (event: KeyboardEvent) => {
    if (!props.isActive || isTyping(event.target)) {
        return;
    }

    // The diff takes the arrow keys to select lines, unless the user is writing about some.
    if (isScrollKey(event) && !event.defaultPrevented) {
        letGoOfCurrent();
    } else if (isScrollKey(event) && lineDraft.selection) {
        setCurrent(lineDraft.selection.path, true);
    }

    if (event.metaKey || event.ctrlKey || event.altKey) {
        return;
    }

    if (!isWritingInSight.value) {
        const fileShortcuts: Record<string, () => void> = { j: () => moveToFile(1), k: () => moveToFile(-1), v: toggleCurrentViewed };

        if (fileShortcuts[event.key] && !(event.target instanceof HTMLElement && event.target.closest('[data-finding-id]'))) {
            event.preventDefault();
            fileShortcuts[event.key]();

            return;
        }
    }

    if (!lineDraft.selection) {
        return;
    }

    if (event.key === 'a' && !isWritingInSight.value && props.permissions.can_run_review) {
        event.preventDefault();
        openComposer('ask');
    } else if (event.key === 'c' && !isWritingInSight.value) {
        event.preventDefault();
        openComposer('comment');
    } else if (event.key === 'Escape') {
        event.preventDefault();

        if (lineDraft.box !== null) {
            closeBox();
        } else {
            select(null);
        }
    }
});

/*
 * "Show in diff" from the Questions tab: make sure the file and line are rendered, then scroll to the line.
 */
let lastRevealNonce = 0;

watch(
    () => props.revealTarget,
    async (target) => {
        if (!target || target.nonce === lastRevealNonce) {
            return;
        }

        lastRevealNonce = target.nonce;

        if (!allFiles.value.some((file) => file.path === target.path)) {
            return;
        }

        showDiff(target.path);

        await nextTick();
        requestAnimationFrame(() => {
            const row = document.querySelector<HTMLElement>(
                `[data-path="${CSS.escape(target.path)}"][data-side="${target.side}"][data-line="${target.line}"]`,
            );

            if (row) {
                row.scrollIntoView({ block: 'center', behavior: 'smooth' });
                row.animate([{ backgroundColor: 'hsl(var(--primary) / 0.3)' }, { backgroundColor: 'transparent' }], {
                    duration: 1800,
                    easing: 'ease-out',
                });
            } else {
                fileCard(target.path)?.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        });
    },
    { immediate: true },
);
</script>

<template>
    <div class="space-y-3" :style="{ '--files-toolbar-height': stickyOffset }">
        <div
            v-if="files.error"
            class="flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
            role="alert"
        >
            <AlertTriangle class="mt-0.5 size-4 shrink-0" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">Couldn't load the changed files from GitHub</p>
                <p class="mt-0.5 text-xs wrap-break-word opacity-90">{{ files.error }}</p>
            </div>
            <Button
                variant="outline"
                size="sm"
                class="shrink-0 border-amber-300 bg-transparent hover:bg-amber-100 dark:border-amber-500/40 dark:hover:bg-amber-500/20"
                :disabled="retrying"
                @click="retry"
            >
                <Loader2 v-if="retrying" class="animate-spin" />
                <RotateCcw v-else />
                Retry
            </Button>
        </div>

        <div v-if="pendingCommentsOnRemovedFiles.length > 0" class="grid gap-2 rounded-lg border bg-muted/30 px-3 py-3">
            <p class="text-xs font-medium text-muted-foreground">Pending comments on files no longer in this pull request</p>
            <PendingCommentCard
                v-for="comment in pendingCommentsOnRemovedFiles"
                :key="comment.id"
                :comment="comment"
                :head-sha="files.head_sha"
                show-location
            />
        </div>

        <template v-if="allFiles.length > 0">
            <div
                ref="toolbar"
                role="toolbar"
                aria-label="Changed files"
                class="sticky top-(--pull-request-bar-height,0px) z-20 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border bg-card px-3 py-2 shadow-xs"
            >
                <div class="flex items-center gap-2">
                    <span v-if="viewedCount === allFiles.length" class="flex items-center gap-1 text-xs font-medium">
                        <Check class="size-3.5 text-emerald-600 dark:text-emerald-400" />
                        {{ allFiles.length === 1 ? 'File viewed' : `All ${allFiles.length} files viewed` }}
                    </span>
                    <span v-else class="text-xs">
                        <span class="font-semibold tabular-nums">{{ viewedCount }}</span> of <span class="tabular-nums">{{ allFiles.length }}</span>
                        {{ allFiles.length === 1 ? 'file' : 'files' }} viewed
                    </span>
                    <div
                        class="h-1.5 w-24 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        :aria-valuenow="viewedCount"
                        :aria-valuemax="allFiles.length"
                        aria-label="Files viewed"
                    >
                        <div class="h-full rounded-full bg-emerald-500 transition-[width]" :style="{ width: `${viewedPercentage}%` }" />
                    </div>
                </div>
                <span class="font-mono text-xs tabular-nums">
                    <span class="text-emerald-600 dark:text-emerald-400">+{{ totalAdditions.toLocaleString() }}</span>
                    <span class="ml-1 text-red-600 dark:text-red-400">−{{ totalDeletions.toLocaleString() }}</span>
                </span>

                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <div class="relative">
                        <Search class="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            :model-value="filter"
                            placeholder="Filter files…"
                            class="h-8 w-44 pl-7 text-xs md:text-xs"
                            aria-label="Filter files by name"
                            @update:model-value="filter = String($event)"
                        />
                    </div>
                    <label class="flex cursor-pointer items-center gap-1.5 text-xs select-none">
                        <Switch :checked="hideViewed" @update:checked="hideViewed = $event" />
                        Hide viewed
                    </label>
                    <div class="inline-flex rounded-md border p-0.5" role="group" aria-label="Diff layout">
                        <button
                            v-for="option in [
                                { value: 'unified', label: 'Unified', icon: Rows2 },
                                { value: 'split', label: 'Side by side', icon: Columns2 },
                            ] as const"
                            :key="option.value"
                            type="button"
                            class="inline-flex size-7 items-center justify-center rounded-sm transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden [&_svg]:size-3.5"
                            :class="
                                layout === option.value
                                    ? 'bg-primary text-primary-foreground'
                                    : 'text-muted-foreground hover:bg-accent hover:text-foreground'
                            "
                            :aria-pressed="layout === option.value"
                            :title="option.label"
                            @click="layout = option.value"
                        >
                            <component :is="option.icon" />
                            <span class="sr-only">{{ option.label }}</span>
                        </button>
                    </div>
                    <Button variant="ghost" size="icon" class="size-8" title="Expand all" @click="setAllExpanded(true)">
                        <ChevronsUpDown />
                        <span class="sr-only">Expand all</span>
                    </Button>
                    <Button variant="ghost" size="icon" class="size-8" title="Collapse all" @click="setAllExpanded(false)">
                        <ChevronsDownUp />
                        <span class="sr-only">Collapse all</span>
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="h-8 px-2 text-xs"
                        :class="{ 'bg-muted': showFileList }"
                        :aria-expanded="showFileList"
                        @click="showFileList = !showFileList"
                    >
                        <ListTree />
                        Files
                    </Button>
                </div>
            </div>

            <p
                v-if="viewedError"
                class="flex items-center gap-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200"
                role="alert"
            >
                <AlertTriangle class="size-3.5 shrink-0" />
                <span class="flex-1">{{ viewedError }}</span>
                <button type="button" class="opacity-75 hover:opacity-100" @click="viewedError = null">
                    <X class="size-3.5" />
                    <span class="sr-only">Dismiss</span>
                </button>
            </p>
            <p v-else-if="syncWarning" class="flex items-center gap-2 px-1 text-xs text-muted-foreground">
                <Info class="size-3.5 shrink-0" />
                <span class="flex-1">{{ syncWarning }}</span>
                <button type="button" class="hover:text-foreground" @click="syncWarning = null">
                    <X class="size-3.5" />
                    <span class="sr-only">Dismiss</span>
                </button>
            </p>

            <p
                v-if="lineDraft.interrupted"
                class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
                role="alert"
            >
                <AlertTriangle class="mt-px size-3.5 shrink-0" />
                <span class="min-w-0 flex-1">
                    New commits changed <span class="font-mono break-all">{{ lineDraft.interrupted }}</span>. Select the lines again to carry on: what
                    you wrote is kept.
                </span>
                <button type="button" class="opacity-75 hover:opacity-100" @click="lineDraft.interrupted = null">
                    <X class="size-3.5" />
                    <span class="sr-only">Dismiss</span>
                </button>
            </p>

            <p class="flex items-start gap-1.5 px-1 text-xs text-muted-foreground">
                <MessageSquarePlus class="mt-px size-3.5 shrink-0" />
                <span>
                    Click a line number (shift-click for a range) or select code, then press
                    <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">c</kbd> to comment on it<span
                        v-if="permissions.can_run_review"
                    >
                        or <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">a</kbd> to ask Claude about it</span
                    >. In a focused diff, <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">↑</kbd>
                    <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">↓</kbd> select lines.
                    <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">j</kbd>
                    <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">k</kbd> move between files and
                    <kbd class="rounded border px-1 font-mono text-[0.625rem] text-foreground">v</kbd> marks one viewed.
                </span>
            </p>

            <nav v-if="showFileList" class="max-h-72 overflow-y-auto rounded-lg border bg-card py-1" aria-label="Changed files">
                <button
                    v-for="file in visibleFiles"
                    :key="file.path"
                    type="button"
                    class="flex w-full items-center gap-2 px-3 py-1 text-left text-xs hover:bg-muted"
                    :title="file.path"
                    @click="jumpTo(file)"
                >
                    <Check v-if="viewed[file.path]" class="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <span v-else class="size-3.5 shrink-0" />
                    <span
                        :class="
                            cn(
                                'w-3 shrink-0 text-center font-mono font-semibold',
                                file.status === 'added' && 'text-emerald-600 dark:text-emerald-400',
                                file.status === 'removed' && 'text-red-600 dark:text-red-400',
                                (file.status === 'renamed' || file.status === 'copied') && 'text-sky-600 dark:text-sky-400',
                                !['added', 'removed', 'renamed', 'copied'].includes(file.status) && 'text-amber-600 dark:text-amber-400',
                            )
                        "
                    >
                        {{ file.status === 'removed' ? 'D' : file.status.charAt(0).toUpperCase() }}
                    </span>
                    <FilePath
                        :path="file.path"
                        class="flex-1 text-muted-foreground"
                        :name-class="viewed[file.path] ? undefined : 'text-foreground'"
                    />
                    <span
                        v-if="findingsForPath.get(file.path)?.length"
                        class="inline-flex shrink-0 items-center gap-0.5 text-violet-600 dark:text-violet-400"
                        :title="`${findingsForPath.get(file.path)?.length} AI finding(s)`"
                    >
                        <Sparkles class="size-3" />
                        {{ findingsForPath.get(file.path)?.length }}
                    </span>
                    <span
                        v-if="threadsForPath.get(file.path)?.length"
                        class="inline-flex shrink-0 items-center gap-0.5 text-violet-600 dark:text-violet-400"
                        :title="`${threadsForPath.get(file.path)?.length} question(s) for Claude`"
                    >
                        <MessageSquareCode class="size-3" />
                        {{ threadsForPath.get(file.path)?.length }}
                    </span>
                    <span class="shrink-0 font-mono tabular-nums">
                        <span class="text-emerald-600 dark:text-emerald-400">+{{ file.additions }}</span>
                        <span class="ml-1 text-red-600 dark:text-red-400">−{{ file.deletions }}</span>
                    </span>
                </button>
                <p v-if="visibleFiles.length === 0" class="px-3 py-2 text-xs text-muted-foreground">No files match.</p>
            </nav>

            <div class="space-y-3">
                <DiffFile
                    v-for="file in visibleFiles"
                    :key="file.path"
                    :file="file"
                    :head-sha="files.head_sha"
                    :pull-request="pullRequest"
                    :viewed="viewed[file.path] ?? false"
                    :changed-since-viewed="changedSinceViewed[file.path] ?? false"
                    :expanded="expanded[file.path] ?? true"
                    :diff-requested="diffRequested[file.path] ?? false"
                    :force-render="forceRendered[file.path] ?? false"
                    :current="isCurrentOutlined && currentPath === file.path"
                    :threads="threadsForPath.get(file.path) ?? NO_THREADS"
                    :review-threads="reviewThreadsForPath.get(file.path) ?? NO_REVIEW_THREADS"
                    :findings="findingsForPath.get(file.path) ?? NO_FINDINGS"
                    :pending-comments="pendingCommentsForPath.get(file.path) ?? NO_PENDING_COMMENTS"
                    :reply-drafts="replyDrafts"
                    :selection="lineDraft.selection?.path === file.path ? lineDraft.selection : null"
                    :composer="lineDraft.selection?.path === file.path ? lineDraft.box : null"
                    :selection-locked="isWritingInSight"
                    :permissions="permissions"
                    :layout="layout"
                    @toggle-viewed="(value: boolean) => setViewed(file, value)"
                    @toggle-expanded="expanded[file.path] = !(expanded[file.path] ?? true)"
                    @load-diff="diffRequested[file.path] = true"
                    @line-click="(index: number, extend: boolean, withKeys: boolean) => selectLine(file, index, extend, withKeys)"
                    @select-rows="(fromIndex: number, toIndex: number) => selectRows(file, fromIndex, toIndex)"
                    @open-composer="openComposer"
                    @close-composer="closeBox"
                    @clear-selection="select(null)"
                />
            </div>

            <div v-if="visibleFiles.length === 0" class="rounded-lg border border-dashed px-6 py-8 text-center text-sm text-muted-foreground">
                No files match.
                <button type="button" class="font-medium text-foreground underline underline-offset-2" @click="showAllFiles">Show all files</button>
            </div>

            <p v-if="threadsOnRemovedFiles > 0" class="px-1 text-xs text-muted-foreground">
                {{ threadsOnRemovedFiles }} question thread{{ threadsOnRemovedFiles === 1 ? ' is' : 's are' }} on files no longer in this pull
                request. See the Questions tab.
            </p>
        </template>

        <div v-else-if="!files.error" class="rounded-lg border border-dashed px-6 py-10 text-center text-sm text-muted-foreground">
            This pull request has no changed files.
        </div>
    </div>
</template>
