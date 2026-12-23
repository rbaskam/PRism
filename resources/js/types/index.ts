import type { LucideIcon } from 'lucide-vue-next';

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
    badge?: number;
    /** What the badge counts, read out with the number, e.g. "awaiting your review". */
    badgeLabel?: string;
}

export interface RecentPullRequest {
    id: number;
    /** e.g. "acme/api#42" */
    reference: string;
    number: number;
    /** The repository's name without its owner, e.g. "api". */
    repository: string;
    title: string;
    state: 'open' | 'closed';
    is_draft: boolean;
    merged_at: string | null;
    /** An AI review found something new since the user last opened the pull request. */
    has_unseen_findings: boolean;
    /** When it came to involve the user: when they were last asked to review it, or else when it was opened. */
    added_at: string | null;
}

export type ClaudeTaskKind = 'review' | 'question' | 'reply' | 'change';

/** A review, question, reply draft or code change that a review runner is working on, or that waits for one. */
export interface ClaudeTask {
    /** e.g. "review-12" */
    id: string;
    kind: ClaudeTaskKind;
    pull_request_id: number;
    /** e.g. "acme/api#42" */
    reference: string;
    title: string;
    status: 'queued' | 'running';
    /** When it started (running) or was queued. */
    since: string | null;
}

/** What Claude's review runners are doing right now. */
export interface ClaudeActivity {
    /** How many run at once (Settings → PR review). */
    runners: number;
    /** Longest running first. */
    running: ClaudeTask[];
    /** Next to start first. */
    queued: ClaudeTask[];
}

export interface GithubUser {
    login: string;
    name: string | null;
    avatar_url: string | null;
}

/** The connected account. */
export interface ConnectedGithubUser extends GithubUser {
    /** GitHub stopped accepting the token, so nothing syncs until the user reconnects. */
    needs_reconnect: boolean;
}

export interface SharedData {
    name: string;
    isNative: boolean;
    /** The installed desktop app explains server problems and offers a restart, instead of showing raw error pages. */
    recoversFromServerProblems: boolean;
    /** The web version is running inside Laravel Sail (Docker), so host CLIs and folders aren't available. */
    isContainer: boolean;
    github: ConnectedGithubUser | null;
    /** Whether Claude is connected, and what a review starts with unless another effort is picked for it. */
    claude: { configured: boolean; effort: ClaudeEffort; max_budget_usd: number | null };
    /** The app lock from Settings → Security. */
    appLock: { enabled: boolean };
    /** The running app version, e.g. "0.1.0". */
    appVersion: string;
    /** Set when a newer GitHub release than the running version exists. */
    update: AppRelease | null;
    /** The newer version this copy has downloaded and installs when it quits or restarts, if any. */
    updateReady: string | null;
    /** Changelog for the version the user just updated to, until they dismiss it. */
    whatsNew: { version: string; notes: string } | null;
    counts: {
        awaiting_review: number;
        unread_inbox: number;
        /** Alerts under the bell in the header that haven't been read. */
        unread_alerts: number;
    };
    /** The reviews, questions, reply drafts and code changes Claude is working on, and the ones waiting their turn. */
    claudeActivity: ClaudeActivity;
    /** The pull requests the user opened most recently, newest first, for the sidebar's "Recently viewed" list. */
    recentPullRequests: RecentPullRequest[];
    /** Open pull requests that came to involve the user in the last week, newest first, for "Recently added". */
    recentlyAddedPullRequests: RecentPullRequest[];
    flash: { success: string | null; error: string | null };
    errors: Record<string, string>;
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
    [key: string]: unknown;
}

export type BreadcrumbItemType = BreadcrumbItem;

/** Where a pull request stands from the connected user's point of view. */
export type ReviewAttention = 'awaiting' | 'approved' | 'changes_requested' | 'commented' | 'assigned' | 'mentioned' | 'authored' | 'none';

/** Only AI reviews can be cancelled. */
export type AiTaskStatus = 'queued' | 'running' | 'completed' | 'failed' | 'cancelled';

export type FindingStatus = 'new' | 'read' | 'not_useful' | 'not_blocker';

export type FindingSeverity = 'critical' | 'high' | 'medium' | 'low';

export type FindingCategory = 'bug' | 'security' | 'duplication' | 'complexity' | 'tests' | 'performance' | 'other';

export type SubmitReviewEvent = 'APPROVE' | 'REQUEST_CHANGES' | 'COMMENT';

export type RequestedReviewer = { type: 'user'; login: string } | { type: 'team'; organization: string; slug: string; name: string };

export interface RepositorySummary {
    id: number;
    full_name: string;
    name: string;
    owner: string;
    /** Reviews of this repository's pull requests use its own prompt instead of the app-wide one. */
    has_custom_review_prompt: boolean;
}

/** The review prompt shown on a repository's page. */
export interface RepositoryReviewPrompt {
    /** The repository's own prompt, or null when it uses the app-wide prompt. */
    custom: string | null;
    app_wide: string;
    max_length: number;
    /** Placeholder (e.g. "{number}") => what it is replaced with. */
    placeholders: Record<string, string>;
}

export interface Repository {
    id: number;
    github_id: number;
    owner: string;
    name: string;
    full_name: string;
    html_url: string;
    default_branch: string | null;
    is_private: boolean;
    is_tracked: boolean;
    local_path: string | null;
    synced_at: string | null;
    /** Present when the repository was loaded with pull request counts. */
    counts?: { open: number; awaiting: number; approved: number; changes_requested: number };
}

/** A repository the GitHub account can access, as returned by GET /github/repositories. */
export interface AvailableRepository {
    github_id: number;
    owner: string;
    name: string;
    full_name: string;
    html_url: string;
    default_branch: string | null;
    is_private: boolean;
    pushed_at: string | null;
    description: string | null;
    is_tracked: boolean;
    has_review_requests: boolean;
}

/** How hard Claude thinks before it answers. */
export type ClaudeEffort = 'low' | 'medium' | 'high' | 'xhigh' | 'max';

export interface ReviewRun {
    id: number;
    status: AiTaskStatus;
    is_active: boolean;
    head_sha: string | null;
    model: string | null;
    /** Null for reviews from before users could choose. */
    effort: ClaudeEffort | null;
    /** The user asked for several agents to review the pull request and check each other's findings. */
    ultracode: boolean;
    prompt: string;
    summary: string | null;
    verdict: 'approve' | 'request_changes' | 'comment' | null;
    new_findings_count: number;
    repeated_findings_count: number;
    resolved_findings_count: number;
    /** The linked checkout couldn't be prepared, so Claude worked from the diff alone. */
    checkout_failed: boolean;
    error: string | null;
    cost_usd: number | null;
    duration_ms: number | null;
    started_at: string | null;
    finished_at: string | null;
    created_at: string | null;
}

export interface PullRequestLabel {
    name: string;
    color: string;
}

export interface PullRequest {
    id: number;
    repository?: RepositorySummary;
    number: number;
    title: string;
    html_url: string;
    /** A merged pull request is closed too, with merged_at set. */
    state: 'open' | 'closed';
    is_draft: boolean;
    author_login: string | null;
    author_avatar_url: string | null;
    head_ref: string | null;
    base_ref: string | null;
    head_sha: string | null;
    /** The pull request comes from a fork; null until PRism has synced it. */
    is_cross_repository: boolean | null;
    /** The "owner/name" its branch lives in: a fork's for cross-repository pull requests. */
    head_repository: string | null;
    /** Why "Fix with Claude" can't send changes to each target (e.g. for a fork), or null when it can. */
    code_change_refusals: Record<CodeChangeTarget, string | null>;
    additions: number;
    deletions: number;
    changed_files: number;
    comments_count: number;
    /**
     * GitHub's overall decision. Where the base branch doesn't require reviews, PRism works it out from the reviewers'
     * latest approvals and change requests, and it's null when there are none.
     */
    review_decision: 'APPROVED' | 'CHANGES_REQUESTED' | 'REVIEW_REQUIRED' | null;
    /** CI status rollup: SUCCESS, FAILURE, ERROR, PENDING, EXPECTED or null. */
    checks_state: string | null;
    /** MERGEABLE, CONFLICTING or UNKNOWN. */
    mergeable: string | null;
    attention: ReviewAttention;
    my_review_state: 'APPROVED' | 'CHANGES_REQUESTED' | 'COMMENTED' | 'DISMISSED' | null;
    my_review_submitted_at: string | null;
    /** Since when it has waited for the user's review (when it was last asked for); null when that isn't known. */
    awaiting_review_since: string | null;
    has_commits_since_my_review: boolean;
    /** The user started a review they haven't submitted: comments drafted in PRism, or a pending review on GitHub. */
    has_unsubmitted_review: boolean;
    /** When a snooze ends; null when the pull request isn't snoozed (or the snooze has ended). */
    snoozed_until: string | null;
    is_review_requested_from_me: boolean;
    is_review_requested_directly: boolean;
    /** Teams ("org/slug") the user belongs to that were asked to review. */
    requested_via_teams: string[];
    /**
     * Teams ("org/slug") the user belongs to that were asked to review, until someone answered for the team. Empty
     * unless the user keeps these pull requests on My pull requests (Settings → PR review).
     */
    answered_team_requests: string[];
    requested_reviewers: RequestedReviewer[];
    labels: PullRequestLabel[];
    is_authored_by_me: boolean;
    is_assigned_to_me: boolean;
    open_findings_count?: number;
    /** The open findings by severity. Present when the pull request was loaded with finding counts. */
    open_findings_by_severity?: Record<FindingSeverity, number>;
    unread_findings_count?: number;
    /** An AI review found something new since the user last opened the pull request. */
    has_unseen_findings: boolean;
    latest_review_run?: ReviewRun | null;
    created_at: string | null;
    updated_at: string | null;
    closed_at: string | null;
    merged_at: string | null;
    synced_at: string | null;
    /** On the pull request's own page: nothing has happened on GitHub since the conversation was read. */
    is_conversation_current?: boolean;
}

export interface ReviewFinding {
    id: number;
    review_run_id: number;
    last_seen_review_run_id: number | null;
    category: FindingCategory;
    category_label: string;
    severity: FindingSeverity;
    path: string | null;
    line: number | null;
    /** The commit its line is numbered in: the last one a review found it on. */
    head_sha: string | null;
    title: string;
    body: string;
    suggestion: string | null;
    status: FindingStatus;
    status_label: string;
    is_resolved: boolean;
    resolved_at: string | null;
    is_posted: boolean;
    posted_at: string | null;
    github_comment_url: string | null;
    /** The finding formatted as a GitHub comment, used to prefill the "post to PR" editor. */
    comment_body: string;
    created_at: string | null;
}

export interface GithubComment {
    node_id: string;
    database_id: number | null;
    author_login: string;
    author_avatar_url: string | null;
    body: string;
    /** HTML rendered and sanitised by GitHub. */
    body_html: string;
    url: string | null;
    created_at: string | null;
}

export interface ReviewThread {
    id: string;
    is_resolved: boolean;
    is_outdated: boolean;
    path: string;
    /** RIGHT for the new version of the file, LEFT for removed lines. Missing from conversations saved by older versions. */
    side?: 'LEFT' | 'RIGHT';
    line: number | null;
    diff_hunk: string | null;
    comments: GithubComment[];
}

export interface SubmittedReview extends GithubComment {
    state: 'APPROVED' | 'CHANGES_REQUESTED' | 'COMMENTED' | 'DISMISSED' | 'PENDING';
}

export interface PullRequestConversation {
    error?: string;
    threads: ReviewThread[];
    comments: GithubComment[];
    reviews: SubmittedReview[];
}

export interface ReplyDraft {
    id: number;
    comment_node_id: string;
    status: AiTaskStatus;
    is_active: boolean;
    instructions: string | null;
    body: string | null;
    error: string | null;
    created_at: string | null;
}

/** A comment on lines kept in the app until the review is submitted, when it's posted with the review. */
export interface PendingReviewComment {
    id: number;
    path: string;
    side: 'LEFT' | 'RIGHT';
    start_line: number | null;
    line: number;
    body: string;
    /** The commit it was written on. */
    head_sha: string | null;
    created_at: string | null;
}

export interface PullRequestPermissions {
    can_run_review: boolean;
    can_post_findings: boolean;
    can_reply_to_comments: boolean;
    can_approve: boolean;
    /** "Fix with Claude" is allowed in settings, Claude is connected and the repository has a local checkout. */
    can_change_code: boolean;
    /** Pushing Claude's changes is allowed in settings. */
    can_push: boolean;
    has_local_checkout: boolean;
}

export interface GithubNotification {
    id: number;
    /** e.g. review_requested, mention, team_mention, author, comment, assign, state_change, ci_activity */
    reason: string;
    subject_type: string;
    subject_title: string;
    html_url: string | null;
    repository_full_name: string;
    pull_request_id: number | null;
    is_unread: boolean;
    updated_at: string | null;
}

export interface ClaudeStatus {
    installed: boolean;
    binary: string | null;
    version: string | null;
    logged_in: boolean | null;
    auth_method: string | null;
    error: string | null;
}

export type ClaudeAuthMode = 'cli_login' | 'api_key' | 'oauth_token';

/** A file changed by a pull request, from GitHub's "list pull request files" API. */
export interface PullRequestFile {
    path: string;
    previous_path: string | null;
    status: 'added' | 'removed' | 'modified' | 'renamed' | 'copied' | 'changed' | 'unchanged';
    additions: number;
    deletions: number;
    /** Blob SHA of the file at the head commit; send it when marking the file viewed. */
    sha: string | null;
    /** Unified diff hunks. Null for binary files and diffs too large for GitHub to return. */
    patch: string | null;
    is_viewed: boolean;
    /** The user viewed an earlier version of this file. */
    changed_since_viewed: boolean;
}

export interface PullRequestFiles {
    error: string | null;
    files: PullRequestFile[];
    /** The commit these files are from; null when they couldn't be loaded. */
    head_sha: string | null;
}

/** A question about highlighted lines of the diff, answered by Claude. Follow-ups have parent_id = the thread's first question. */
export interface CodeQuestion {
    id: number;
    parent_id: number | null;
    path: string;
    /** RIGHT = new version (line numbers on the new side), LEFT = old version (removed lines). */
    side: 'RIGHT' | 'LEFT';
    start_line: number;
    end_line: number;
    /** e.g. "app/Foo.php:12-18" */
    location: string;
    selected_code: string;
    prompt: string;
    status: AiTaskStatus;
    is_active: boolean;
    /** GitHub-flavoured markdown written by Claude (plain text, not HTML). */
    answer: string | null;
    suggested_code: string | null;
    error: string | null;
    head_sha: string | null;
    model: string | null;
    cost_usd: number | null;
    duration_ms: number | null;
    /** When Claude started answering (null while queued). */
    started_at: string | null;
    created_at: string | null;
}

/** A PRism release on GitHub. */
export interface AppRelease {
    version: string;
    name: string;
    /** The release page on GitHub. */
    url: string;
    /** The installer for this computer (.dmg / .exe), or the release page when none matched. */
    download_url: string;
    /** Release notes in markdown. */
    notes: string;
    published_at: string | null;
}

/** A version section of CHANGELOG.md. notes is markdown (### Added, - item…). */
export interface ChangelogVersion {
    version: string;
    date: string | null;
    notes: string;
}

export type CodeChangeStatus = 'queued' | 'running' | 'ready' | 'no_changes' | 'pushing' | 'pushed' | 'discarded' | 'failed' | 'cancelled';

/** pull_request_branch = push onto the PR's branch; new_pull_request = push a new branch and open a PR into the PR's branch. */
export type CodeChangeTarget = 'pull_request_branch' | 'new_pull_request';

/** Changes Claude made to a pull request's code in a worktree ("Fix with Claude"). */
export interface CodeChange {
    id: number;
    status: CodeChangeStatus;
    is_active: boolean;
    target: CodeChangeTarget;
    destination_branch: string;
    /** The "owner/name" the changes are pushed to. */
    destination_repository: string;
    /** The changes go onto a fork's branch, not a branch of the pull request's repository. */
    pushes_to_fork: boolean;
    /** Why ready changes can't be pushed (too big to have been reviewed in full, a fork that refuses them), or null. */
    push_refusal: string | null;
    instructions: string | null;
    finding_ids: number[];
    /** Review comments Claude was asked to address. */
    comments: { author: string; body: string; path?: string | null; line?: number | null }[];
    /** Claude's summary in markdown. */
    summary: string | null;
    commits: { sha: string; message: string }[];
    /** Unified diff of all commits (git diff base..HEAD), possibly several files. */
    diff: string | null;
    /** The diff was too big to keep in full, so the changes can't be pushed from PRism. */
    diff_truncated: boolean;
    files_changed: number;
    additions: number;
    deletions: number;
    error: string | null;
    model: string | null;
    cost_usd: number | null;
    duration_ms: number | null;
    pushed_branch: string | null;
    created_pull_request_url: string | null;
    started_at: string | null;
    pushed_at: string | null;
    created_at: string | null;
}

/** An alert PRism raised, listed under the bell in the header. */
export interface AppAlert {
    id: number;
    /** The alert kind, as in Settings → Notifications: review_requests, mentions, new_pull_requests, review_finished… */
    type: string;
    title: string;
    body: string | null;
    /** A path in the app, or a github.com link. */
    url: string | null;
    is_read: boolean;
    created_at: string | null;
}

/** How long AI reviews usually take, from the latest ones of this repository or, with too few of those, of all. */
export interface TypicalReviewDuration {
    duration_ms: number;
    scope: 'repository' | 'all';
}

/** The user's own reviewing over the period of the Stats page. */
export interface ReviewerStats {
    totals: {
        /** Pull requests the user, or one of their teams, was asked to review. */
        requests: number;
        reviews: number;
        approved: number;
        changes_requested: number;
        commented: number;
        /** Median time from the request to the user's review; null without a review that followed a request. */
        typical_time_to_review_ms: number | null;
    };
    /** When each request came in, oldest first. */
    requests: string[];
    /** Each review the user submitted, oldest first. */
    reviews: { at: string; state: 'APPROVED' | 'CHANGES_REQUESTED' | 'COMMENTED' }[];
}

export type ClaudeWorkKind = 'review' | 'question' | 'change';

/** What Claude did over the period of the Stats page. */
export interface ClaudeUsageStats {
    totals: {
        reviews: number;
        questions: number;
        code_changes: number;
        duration_ms: number;
        cost_usd: number;
        cost_by_kind: Record<ClaudeWorkKind, number>;
        typical_review_duration_ms: number | null;
        findings: number;
        not_useful_findings: number;
    };
    /** Each piece of work that took time or reported a cost, oldest first. */
    work: { at: string; kind: ClaudeWorkKind; cost_usd: number; duration_ms: number }[];
    /** Most expensive first. */
    repositories: {
        id: number;
        full_name: string;
        has_custom_review_prompt: boolean;
        reviews: number;
        duration_ms: number;
        cost_usd: number;
        typical_review_duration_ms: number | null;
        findings: number;
        not_useful_findings: number;
    }[];
}
