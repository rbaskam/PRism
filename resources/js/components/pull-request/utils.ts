import { HttpError, LOCKED } from '@/lib/http';
import type {
    AiTaskStatus,
    CodeChange,
    CodeChangeStatus,
    CodeChangeTarget,
    PullRequest,
    PullRequestPermissions,
    ReplyDraft,
    ReviewFinding,
    ReviewRun,
    SharedData,
    SubmittedReview,
} from '@/types';
import type { Page, VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';

/** The comment an AI reply draft is linked to, and the discussion Claude gets as context. */
export interface DraftTarget {
    /** A review thread's last comment, or the last pull request conversation comment. */
    nodeId: string;
    databaseId: number | null;
    type: 'review_thread' | 'conversation';
    /** The discussion so far, oldest first. */
    context: { author: string; body: string }[];
    path?: string | null;
    diffHunk?: string | null;
}

/** Whether the user is typing there, or in a dialog: keys then mean text rather than a shortcut, and the focus should stay. */
export function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || !!target.closest('[role="dialog"]'))
    );
}

type BadgeVariant = 'default' | 'secondary' | 'outline' | 'success' | 'danger' | 'warning' | 'info' | 'muted';

/**
 * Options for actions on the pull request page. The conversation and changed files are read live from GitHub,
 * so they are left out of the reload that follows an action (no skeleton, no extra API calls) and refreshed on their own.
 */
export function pageVisit(options: VisitOptions = {}): VisitOptions {
    return { preserveScroll: true, except: ['conversation', 'files'], ...options };
}

/**
 * A background request was refused because the app locked itself while the user was away. Reloading the page brings up
 * the lock screen, which returns to this page once it's unlocked.
 */
export function showLockScreenIfLocked(error: unknown): void {
    if (error instanceof HttpError && error.status === LOCKED) {
        router.reload(pageVisit());
    }
}

/** Whether a comment or question was written on an earlier commit than the one on screen. */
export function isOnEarlierCommit(written: { head_sha: string | null }, headSha: string | null): boolean {
    return written.head_sha !== null && headSha !== null && written.head_sha !== headSha;
}

/** Whether the redirect back carried an error flash, e.g. Claude isn't connected. */
export function failedWithFlash(page: Page): boolean {
    return Boolean((page.props as unknown as SharedData).flash?.error);
}

/**
 * PRism reads the pull request itself again along with its conversation, so show that too once the conversation is in.
 */
export function showRefreshedPullRequest(): void {
    router.reload({ only: ['pullRequest', 'bodyHtml', 'reviewPrompt'] });
}

/**
 * Re-reads a pull request and its conversation from GitHub while keeping the current one on screen. Does nothing when
 * the user has gone to another page in the meantime.
 */
export function refreshConversation(pullRequestId: number, options: Pick<VisitOptions, 'onStart' | 'onFinish'> = {}): void {
    if (window.location.pathname === new URL(route('pull-requests.show', { pullRequest: pullRequestId })).pathname) {
        router.reload({ only: ['conversation'], onSuccess: showRefreshedPullRequest, ...options });
    }
}

/**
 * The replies Claude drafted for a discussion, latest first, as long as they are still to be sent. A draft belongs to
 * the comment that was the last one when it was asked for. It stays when others comment after that, and is done with
 * once the user does.
 */
export function openReplyDrafts(
    drafts: ReplyDraft[],
    comments: { node_id: string; author_login: string }[],
    login: string | undefined,
): ReplyDraft[] {
    const lastOwnComment = comments.findLastIndex((comment) => comment.author_login === login);

    return drafts.filter((draft) => {
        const position = comments.findIndex((comment) => comment.node_id === draft.comment_node_id);

        return position !== -1 && position >= lastOwnComment;
    });
}

/** What can be picked each time a review starts. Without an effort it's the one in Settings → Claude. */
export type ReviewChoices = Pick<ReviewRun, 'effort' | 'ultracode'>;

/** Queues an AI review of the pull request. */
export function startReviewRun(pullRequestId: number, { effort, ultracode }: ReviewChoices, options: VisitOptions = {}): void {
    router.post(route('pull-requests.review-runs.store', { pullRequest: pullRequestId }), { effort, ultracode }, pageVisit(options));
}

/** Queues AI reviews of several pull requests, e.g. the ones selected in a list. Claude reviews them in this order. */
export function startReviewRuns(pullRequestIds: number[], { effort, ultracode }: ReviewChoices, options: VisitOptions = {}): void {
    router.post(
        route('review-runs.bulk-store'),
        { pull_request_ids: pullRequestIds, effort, ultracode },
        { preserveScroll: true, preserveState: true, ...options },
    );
}

/** "opus · xhigh effort · ultracode": what a review ran with, as far as that was recorded. */
export function reviewRunSetup(run: Pick<ReviewRun, 'model' | 'effort' | 'ultracode'>): string {
    return [run.model, run.effort && `${run.effort} effort`, run.ultracode && 'ultracode'].filter(Boolean).join(' · ');
}

/** Stops an AI review that hasn't finished. */
export function cancelReviewRun(reviewRunId: number, options: VisitOptions = {}): void {
    router.post(route('review-runs.cancel', { reviewRun: reviewRunId }), {}, pageVisit(options));
}

export const runStatusStyles: Record<AiTaskStatus, { label: string; badge: BadgeVariant }> = {
    queued: { label: 'Queued', badge: 'muted' },
    running: { label: 'Reviewing', badge: 'info' },
    completed: { label: 'Completed', badge: 'success' },
    failed: { label: 'Failed', badge: 'danger' },
    cancelled: { label: 'Cancelled', badge: 'muted' },
};

export const verdictStyles: Record<NonNullable<ReviewRun['verdict']>, { label: string; badge: BadgeVariant }> = {
    approve: { label: 'Claude suggests approving', badge: 'success' },
    request_changes: { label: 'Claude suggests changes', badge: 'danger' },
    comment: { label: 'Claude has comments', badge: 'info' },
};

export const reviewStateStyles: Record<SubmittedReview['state'], { label: string; badge: BadgeVariant }> = {
    APPROVED: { label: 'Approved', badge: 'success' },
    CHANGES_REQUESTED: { label: 'Changes requested', badge: 'danger' },
    COMMENTED: { label: 'Commented', badge: 'info' },
    DISMISSED: { label: 'Dismissed', badge: 'muted' },
    PENDING: { label: 'Pending', badge: 'muted' },
};

/**
 * How a review's findings are coloured wherever they are drawn (the counts under a review and the review history
 * chart): violet for new, like everything else AI, green for resolved, and a quiet grey for the ones still there.
 */
export const findingTrendStyles = {
    new: { label: 'New', swatch: 'bg-violet-600 dark:bg-violet-500' },
    repeated: { label: 'Still present', swatch: 'bg-muted-foreground/50' },
    resolved: { label: 'Resolved', swatch: 'bg-emerald-600 dark:bg-emerald-500' },
} as const;

/** "$0.42" */
export function formatCost(cost: number | null | undefined): string {
    if (cost == null) {
        return '';
    }

    const value = Number(cost);

    return value > 0 && value < 0.01 ? '<$0.01' : `$${value.toFixed(2)}`;
}

/**
 * The start of a longer text on one line, for a row that cuts it short. It is longer than any row is wide, so the row
 * always shows that there is more.
 */
export function excerpt(text: string): string {
    return text.replace(/\s+/g, ' ').trim().slice(0, 400);
}

/** "app/Models/User.php:42", or null for general findings. */
export function findingLocation(finding: Pick<ReviewFinding, 'path' | 'line'>): string | null {
    if (!finding.path) {
        return null;
    }

    return finding.line ? `${finding.path}:${finding.line}` : finding.path;
}

/** The user decided a finding doesn't need doing: "Not useful" or "Not a blocker". */
export function isDismissedFinding(finding: Pick<ReviewFinding, 'status'>): boolean {
    return finding.status === 'not_useful' || finding.status === 'not_blocker';
}

/**
 * Whether a finding still needs attention: the code still has the problem and the user hasn't dismissed it. The lists
 * of pull requests count findings the same way, so a pull request shows one number of open findings everywhere.
 */
export function isOpenFinding(finding: Pick<ReviewFinding, 'status' | 'is_resolved'>): boolean {
    return !finding.is_resolved && !isDismissedFinding(finding);
}

/** The last review that finished: the one whose summary and findings are on the page. */
export function latestCompletedReviewRun(reviewRuns: ReviewRun[]): ReviewRun | null {
    return reviewRuns.find((run) => run.status === 'completed') ?? null;
}

/** Whether commits were pushed after the last review that finished, so it no longer covers the pull request. */
export function isReviewOutOfDate(pullRequest: Pick<PullRequest, 'head_sha'>, reviewRuns: ReviewRun[]): boolean {
    const reviewedSha = latestCompletedReviewRun(reviewRuns)?.head_sha;

    return reviewedSha != null && pullRequest.head_sha != null && reviewedSha !== pullRequest.head_sha;
}

export function shortSha(sha: string | null | undefined): string {
    return sha ? sha.slice(0, 7) : '';
}

/** Local date and time to the minute, e.g. "2 Dec 2026, 14:03", for title tooltips next to relative times. */
export function formatDateTime(iso: string | null | undefined): string {
    return iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '';
}

/** When a run started waiting or working, for the live elapsed timer. */
export function runStartedAt(run: ReviewRun): string | null {
    return run.status === 'running' ? (run.started_at ?? run.created_at) : run.created_at;
}

export const codeChangeStatusStyles: Record<CodeChangeStatus, { label: string; badge: BadgeVariant }> = {
    queued: { label: 'Queued', badge: 'muted' },
    running: { label: 'Changing code', badge: 'info' },
    ready: { label: 'Ready to review', badge: 'warning' },
    no_changes: { label: 'No changes', badge: 'muted' },
    pushing: { label: 'Pushing', badge: 'info' },
    pushed: { label: 'Pushed', badge: 'success' },
    discarded: { label: 'Discarded', badge: 'muted' },
    failed: { label: 'Failed', badge: 'danger' },
    cancelled: { label: 'Cancelled', badge: 'muted' },
};

/** A setting to fix before an action is available, e.g. "Connect Claude" → Settings → Claude. */
export interface SettingsBlocker {
    label: string;
    href: string;
}

/** What stops "Fix with Claude" from being used, each with the settings page that fixes it. */
export function codeChangeBlockers(permissions: PullRequestPermissions): SettingsBlocker[] {
    const blockers: SettingsBlocker[] = [];

    if (!permissions.can_run_review) {
        blockers.push({ label: 'Connect Claude in Settings → Claude', href: route('settings.claude') });
    }

    if (!permissions.has_local_checkout) {
        blockers.push({ label: 'Link a local checkout in Settings → GitHub', href: route('settings.github') });
    }

    if (!permissions.can_change_code && blockers.length === 0) {
        blockers.push({ label: 'Turn on code changes in Settings → PR review', href: route('settings.review') });
    }

    return blockers;
}

/** What the "Fix with Claude" dialog starts with, e.g. a finding to fix or a failed attempt to try again. */
export interface CodeChangeDraft {
    instructions?: string | null;
    findingIds?: number[];
    /** Review comments to address, chosen again when their threads are still unresolved. */
    comments?: CodeChange['comments'];
    target?: CodeChangeTarget;
}
