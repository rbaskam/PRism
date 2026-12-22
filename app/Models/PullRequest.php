<?php

namespace App\Models;

use App\Enums\CodeChangeTarget;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\ReviewAttention;
use App\Enums\ReviewState;
use Database\Factories\PullRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $repository_id
 * @property string $node_id
 * @property int $number
 * @property string $title
 * @property string|null $body_html
 * @property string $html_url
 * @property string $state
 * @property bool $is_draft
 * @property string|null $author_login
 * @property string|null $author_avatar_url
 * @property string|null $head_ref
 * @property string|null $base_ref
 * @property string|null $head_sha
 * @property bool|null $is_cross_repository
 * @property string|null $head_repository
 * @property bool $maintainer_can_modify
 * @property int $additions
 * @property int $deletions
 * @property int $changed_files
 * @property int $comments_count
 * @property string|null $review_decision
 * @property string|null $checks_state
 * @property string|null $mergeable
 * @property ReviewState|null $my_review_state
 * @property Carbon|null $my_review_submitted_at
 * @property string|null $my_review_commit_sha
 * @property Carbon|null $review_requested_at
 * @property Carbon|null $review_requests_handled_until
 * @property bool $is_review_requested_from_me
 * @property bool $is_review_requested_directly
 * @property list<string>|null $requested_via_teams
 * @property list<string>|null $answered_team_requests
 * @property list<array<string, string>>|null $requested_reviewers
 * @property list<array{name: string, color: string}>|null $labels
 * @property bool $is_authored_by_me
 * @property bool $is_assigned_to_me
 * @property bool $is_mentioned
 * @property bool $has_my_comments
 * @property bool $has_my_pending_review
 * @property Carbon|null $github_created_at
 * @property Carbon|null $github_updated_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $merged_at
 * @property Carbon|null $synced_at
 * @property array{threads: list<array<string, mixed>>, comments: list<array<string, mixed>>, reviews: list<array<string, mixed>>}|null $conversation
 * @property Carbon|null $conversation_synced_at
 * @property array{files: list<array<string, mixed>>, github_viewed_states: array<string, string>}|null $files_snapshot
 * @property string|null $files_head_sha
 * @property Carbon|null $snoozed_until
 * @property Carbon|null $last_viewed_at
 * @property Carbon|null $unseen_findings_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PullRequest extends Model
{
    /** @use HasFactory<PullRequestFactory> */
    use HasFactory;

    public const STATE_OPEN = 'open';

    public const STATE_CLOSED = 'closed';

    /**
     * How long closed pull requests stay in the lists (behind the "Recently closed" filter).
     */
    public const RECENTLY_CLOSED_DAYS = 14;

    /**
     * How many recently viewed pull requests the sidebar lists.
     */
    public const RECENTLY_VIEWED_LIMIT = 5;

    /**
     * How many pull requests the sidebar's "Recently added" list shows.
     */
    public const RECENTLY_ADDED_LIMIT = 5;

    /**
     * A pull request stops counting as recently added this long after it came to involve the user.
     */
    public const RECENTLY_ADDED_DAYS = 7;

    /**
     * The columns holding a pull request's description, conversation and diff as last fetched from GitHub. One pull
     * request's can run to megabytes, so lists leave them out (see scopeWithoutCachedContent).
     */
    public const CACHED_CONTENT = ['body_html', 'conversation', 'files_snapshot'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'repository_id',
        'node_id',
        'number',
        'title',
        'body_html',
        'html_url',
        'state',
        'is_draft',
        'author_login',
        'author_avatar_url',
        'head_ref',
        'base_ref',
        'head_sha',
        'is_cross_repository',
        'head_repository',
        'maintainer_can_modify',
        'additions',
        'deletions',
        'changed_files',
        'comments_count',
        'review_decision',
        'checks_state',
        'mergeable',
        'my_review_state',
        'my_review_submitted_at',
        'my_review_commit_sha',
        'review_requested_at',
        'review_requests_handled_until',
        'is_review_requested_from_me',
        'is_review_requested_directly',
        'requested_via_teams',
        'answered_team_requests',
        'requested_reviewers',
        'labels',
        'is_authored_by_me',
        'is_assigned_to_me',
        'is_mentioned',
        'has_my_comments',
        'has_my_pending_review',
        'github_created_at',
        'github_updated_at',
        'closed_at',
        'merged_at',
        'synced_at',
        'conversation',
        'conversation_synced_at',
        'files_snapshot',
        'files_head_sha',
        'snoozed_until',
        'last_viewed_at',
        'unseen_findings_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_draft' => 'boolean',
            'is_cross_repository' => 'boolean',
            'maintainer_can_modify' => 'boolean',
            'my_review_state' => ReviewState::class,
            'my_review_submitted_at' => 'datetime',
            'review_requested_at' => 'datetime',
            'review_requests_handled_until' => 'datetime',
            'is_review_requested_from_me' => 'boolean',
            'is_review_requested_directly' => 'boolean',
            'requested_via_teams' => 'array',
            'answered_team_requests' => 'array',
            'requested_reviewers' => 'array',
            'labels' => 'array',
            'is_authored_by_me' => 'boolean',
            'is_assigned_to_me' => 'boolean',
            'is_mentioned' => 'boolean',
            'has_my_comments' => 'boolean',
            'has_my_pending_review' => 'boolean',
            'github_created_at' => 'datetime',
            'github_updated_at' => 'datetime',
            'closed_at' => 'datetime',
            'merged_at' => 'datetime',
            'synced_at' => 'datetime',
            'conversation' => 'array',
            'conversation_synced_at' => 'datetime',
            'files_snapshot' => 'array',
            'snoozed_until' => 'datetime',
            'last_viewed_at' => 'datetime',
            'unseen_findings_at' => 'datetime',
        ];
    }

    /**
     * A snoozed pull request wakes up as soon as new commits are pushed to it.
     */
    protected static function booted(): void
    {
        static::saving(function (PullRequest $pullRequest): void {
            if ($pullRequest->snoozed_until !== null && $pullRequest->isDirty('head_sha') && $pullRequest->getOriginal('head_sha') !== null) {
                $pullRequest->snoozed_until = null;
            }

            // The saved diff was made against the branch it was going into before.
            if ($pullRequest->isDirty('base_ref') && $pullRequest->getOriginal('base_ref') !== null) {
                $pullRequest->files_head_sha = null;
            }
        });
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return HasMany<ReviewRun, $this>
     */
    public function reviewRuns(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }

    /**
     * @return HasOne<ReviewRun, $this>
     */
    public function latestReviewRun(): HasOne
    {
        return $this->hasOne(ReviewRun::class)->latestOfMany();
    }

    /**
     * @return HasMany<ReviewFinding, $this>
     */
    public function findings(): HasMany
    {
        return $this->hasMany(ReviewFinding::class);
    }

    /**
     * Comments on lines kept until the user submits their review.
     *
     * @return HasMany<PendingReviewComment, $this>
     */
    public function pendingReviewComments(): HasMany
    {
        return $this->hasMany(PendingReviewComment::class);
    }

    /**
     * @return HasMany<CodeQuestion, $this>
     */
    public function codeQuestions(): HasMany
    {
        return $this->hasMany(CodeQuestion::class);
    }

    /**
     * @return HasMany<CodeChange, $this>
     */
    public function codeChanges(): HasMany
    {
        return $this->hasMany(CodeChange::class);
    }

    /**
     * @return HasMany<PullRequestFileView, $this>
     */
    public function fileViews(): HasMany
    {
        return $this->hasMany(PullRequestFileView::class);
    }

    /**
     * @return HasMany<ReplyDraft, $this>
     */
    public function replyDrafts(): HasMany
    {
        return $this->hasMany(ReplyDraft::class);
    }

    /**
     * Scope the query to open pull requests.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('state', self::STATE_OPEN);
    }

    /**
     * Scope the query to leave out the description, conversation and diff saved from GitHub, which only a pull
     * request's own page shows. Use it for lists, before adding counts to the query: it replaces the selected columns.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeWithoutCachedContent(Builder $query): void
    {
        $query->select($this->qualifyColumns(array_values(array_diff(
            [$this->getKeyName(), ...$this->getFillable(), $this->getCreatedAtColumn(), $this->getUpdatedAtColumn()],
            self::CACHED_CONTENT,
        ))));
    }

    /**
     * Scope the query to open pull requests and ones closed or merged recently, so their AI reviews stay reachable.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeOpenOrRecentlyClosed(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('state', self::STATE_OPEN)
            ->orWhere('closed_at', '>=', now()->subDays(self::RECENTLY_CLOSED_DAYS)));
    }

    /**
     * Scope the query to the pull requests the user opened in the app, in tracked repositories, most recent first.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeRecentlyViewed(Builder $query): void
    {
        $query->whereNotNull('last_viewed_at')
            ->whereHas('repository', fn (Builder $query) => $query->tracked())
            ->orderByDesc('last_viewed_at')
            ->orderByDesc('id');
    }

    /**
     * Scope the query to the open pull requests in tracked repositories that came to involve the user in the last
     * week, newest first: by when their review was last asked for, or else when the pull request was opened.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeRecentlyAdded(Builder $query, bool $withAnsweredTeamRequests = false): void
    {
        $addedAt = 'coalesce(review_requested_at, github_created_at)';

        $query->open()
            ->involvingMe($withAnsweredTeamRequests)
            ->whereHas('repository', fn (Builder $query) => $query->tracked())
            ->whereRaw("{$addedAt} >= ?", [now()->subDays(self::RECENTLY_ADDED_DAYS)])
            ->orderByRaw("{$addedAt} desc")
            ->orderByDesc('id');
    }

    /**
     * When the pull request came to involve the user: when their review was last asked for, or else when it was
     * opened.
     */
    public function addedAt(): ?Carbon
    {
        return $this->review_requested_at ?? $this->github_created_at;
    }

    /**
     * Scope the query to pull requests the user hasn't snoozed, or whose snooze has ended.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeNotSnoozed(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
    }

    /**
     * Scope the query to open pull requests waiting on the user's review, leaving out snoozed ones: ones they're asked
     * to review, and someone else's they started a review of in PRism without submitting it. This is what the
     * sidebar, the Dock badge and the repository cards count. Repositories the user stopped tracking don't count: their
     * pull requests are neither listed nor synced.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeAwaitingMyReview(Builder $query): void
    {
        $query->open()
            ->where(fn (Builder $query) => $query
                ->where('is_review_requested_from_me', true)
                ->orWhere(fn (Builder $query) => $query->where('is_authored_by_me', false)->has('pendingReviewComments')))
            ->whereHas('repository', fn (Builder $query) => $query->tracked())
            ->notSnoozed();
    }

    /**
     * Load whether each pull request has review comments the user drafted in PRism, for attention() and
     * hasUnsubmittedReview(), without a query per pull request.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeWithDraftReviewComments(Builder $query): void
    {
        $query->withExists('pendingReviewComments');
    }

    /**
     * Scope the query to pull requests the connected user is involved in, including ones that were merged or closed
     * while they were asked to review them. Ones a teammate reviewed for one of the user's teams count only when asked
     * for: GitHub drops a team's request once any member reviews, which leaves nothing for the user to do.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeInvolvingMe(Builder $query, bool $withAnsweredTeamRequests = false): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('is_authored_by_me', true)
            ->orWhere('is_review_requested_from_me', true)
            ->orWhere('is_assigned_to_me', true)
            ->orWhereNotNull('my_review_state')
            ->orWhere('has_my_comments', true)
            ->orWhere('is_mentioned', true)
            ->orHas('pendingReviewComments')
            ->orWhere(fn (Builder $query) => $query
                ->where('state', self::STATE_CLOSED)
                ->where(fn (Builder $query) => $query
                    ->where('is_review_requested_directly', true)
                    ->orWhereJsonLength('requested_via_teams', '>', 0)))
            ->when($withAnsweredTeamRequests, fn (Builder $query) => $query->orWhereJsonLength('answered_team_requests', '>', 0)));
    }

    /**
     * Load the finding counts shown in pull request lists.
     *
     * @param  Builder<PullRequest>  $query
     */
    public function scopeWithFindingCounts(Builder $query): void
    {
        $open = fn (Builder $query): Builder => $query
            ->whereNull('resolved_at')
            ->whereIn('status', FindingStatus::open());

        $query->withCount([
            'findings as open_findings_count' => $open,
            'findings as unread_findings_count' => fn (Builder $query) => $query
                ->whereNull('resolved_at')
                ->where('status', FindingStatus::New),
            // The open findings again per severity, so a list can show a critical one apart from a few low ones.
            ...collect(FindingSeverity::cases())->mapWithKeys(fn (FindingSeverity $severity): array => [
                "findings as open_{$severity->value}_findings_count" => fn (Builder $query) => $open($query)->where('severity', $severity),
            ])->all(),
        ]);
    }

    public function isSnoozed(): bool
    {
        return $this->snoozed_until?->isFuture() ?? false;
    }

    /**
     * Work out where the pull request stands from the connected user's point of view.
     */
    public function attention(): ReviewAttention
    {
        if ($this->is_authored_by_me) {
            return ReviewAttention::Authored;
        }

        if ($this->is_review_requested_from_me || $this->hasDraftReviewComments()) {
            return ReviewAttention::AwaitingMyReview;
        }

        return match ($this->my_review_state) {
            ReviewState::Approved => ReviewAttention::Approved,
            ReviewState::ChangesRequested => ReviewAttention::ChangesRequested,
            ReviewState::Commented => ReviewAttention::Commented,
            default => match (true) {
                $this->is_assigned_to_me => ReviewAttention::Assigned,
                $this->has_my_comments => ReviewAttention::Commented,
                $this->is_mentioned => ReviewAttention::Mentioned,
                default => ReviewAttention::None,
            },
        };
    }

    /**
     * Since when the open pull request has waited for the user's review: when the review still asked of them, or of
     * one of their teams, was last asked for. Null when nothing is asked of them any more (it waits because GitHub
     * dismissed their review, or they started one they haven't submitted) and when they gave a verdict after the
     * last request on record: both leave no known time it began to wait again. A comment doesn't answer a request.
     */
    public function awaitingReviewSince(): ?Carbon
    {
        $isAskedToReview = $this->is_review_requested_directly || ($this->requested_via_teams ?? []) !== [];

        if ($this->state !== self::STATE_OPEN || ! $isAskedToReview || $this->review_requested_at === null) {
            return null;
        }

        $hasGivenVerdictSince = $this->my_review_state !== null
            && $this->my_review_state !== ReviewState::Commented
            && $this->my_review_submitted_at?->gte($this->review_requested_at) === true;

        return $hasGivenVerdictSince ? null : $this->review_requested_at;
    }

    /**
     * Whether the user started a review they haven't submitted yet: comments drafted in PRism, or a pending review
     * on GitHub.
     */
    public function hasUnsubmittedReview(): bool
    {
        return ($this->state === self::STATE_OPEN && $this->has_my_pending_review) || $this->hasDraftReviewComments();
    }

    /**
     * Whether the user drafted review comments in PRism on this open pull request and hasn't submitted them yet. Uses
     * the value loaded by withDraftReviewComments() when there is one.
     */
    private function hasDraftReviewComments(): bool
    {
        if ($this->state !== self::STATE_OPEN || $this->is_authored_by_me) {
            return false;
        }

        return (bool) ($this->attributes['pending_review_comments_exists'] ?? $this->pendingReviewComments()->exists());
    }

    /**
     * Determine whether commits were pushed after the user's latest review. GitHub also keeps a review of the user's
     * own pull request when they reply to a comment on its code, which isn't one to come back to.
     */
    public function hasCommitsSinceMyReview(): bool
    {
        return ! $this->is_authored_by_me
            && $this->my_review_commit_sha !== null
            && $this->head_sha !== null
            && $this->my_review_commit_sha !== $this->head_sha;
    }

    /**
     * Whether the saved conversation is still current: nothing has happened on GitHub since it was fetched.
     */
    public function hasCurrentConversation(): bool
    {
        return $this->conversation !== null
            && $this->conversation_synced_at !== null
            && ($this->github_updated_at === null || $this->conversation_synced_at->gte($this->github_updated_at));
    }

    /**
     * Why Claude's changes can't go to a target, or null when they can.
     *
     * A finished pull request takes no more of them: pushing would bring its deleted branch back, and never reach the
     * branch it was merged into.
     *
     * A pull request from a fork brings code from someone who can't push to this repository, so PRism never pushes
     * that code to a branch here: a fix goes onto the fork's own branch, and only when its author lets maintainers
     * edit it.
     */
    public function codeChangeRefusal(CodeChangeTarget $target): ?string
    {
        if ($this->state !== self::STATE_OPEN) {
            return $this->merged_at !== null
                ? 'This pull request is already merged, so changes to it would go nowhere.'
                : 'This pull request is closed. Reopen it on GitHub to change its code.';
        }

        if ($this->is_cross_repository === null) {
            return 'PRism needs to refresh this pull request from GitHub first. Try again in a moment.';
        }

        if (! $this->is_cross_repository) {
            return null;
        }

        return match ($target) {
            CodeChangeTarget::NewPullRequest => 'This pull request comes from a fork, so PRism won\'t push its code to a new branch in this repository.',
            CodeChangeTarget::PullRequestBranch => match (true) {
                $this->head_repository === null => 'The fork this pull request comes from no longer exists, so there is no branch to push to.',
                ! $this->maintainer_can_modify => "This pull request comes from a fork ({$this->head_repository}) whose author doesn't allow edits from maintainers.",
                default => null,
            },
        };
    }

    /**
     * Remember that the user just opened the pull request, for the sidebar's "Recently viewed" list, and that they've
     * now seen any new AI findings. Its updated_at is left alone, since nothing about the pull request itself changed.
     */
    public function markViewed(): void
    {
        static::withoutTimestamps(fn () => $this->update(['last_viewed_at' => now(), 'unseen_findings_at' => null]));
    }

    /**
     * Point out the pull request in lists until the user opens it, because an AI review found something new.
     */
    public function markFindingsUnseen(): void
    {
        static::withoutTimestamps(fn () => $this->update(['unseen_findings_at' => now()]));
    }

    /**
     * The user saw the findings, e.g. they arrived on the pull request page while it was open.
     */
    public function markFindingsSeen(): void
    {
        if ($this->unseen_findings_at !== null) {
            static::withoutTimestamps(fn () => $this->update(['unseen_findings_at' => null]));
        }
    }

    public function hasUnseenFindings(): bool
    {
        return $this->unseen_findings_at !== null;
    }

    /**
     * Get the "owner/name#123" reference for the pull request.
     */
    public function reference(): string
    {
        return $this->repository->full_name.'#'.$this->number;
    }
}
