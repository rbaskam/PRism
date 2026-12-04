<?php

namespace App\Actions;

use App\Enums\FindingStatus;
use App\Enums\ReviewState;
use App\Enums\SubmitReviewEvent;
use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Services\AppSettings;
use App\Services\Github\GithubClient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\RequestException;

/**
 * Approves, requests changes on, or comments on a pull request, optionally attaching findings as inline comments.
 * The user's pending comments on lines are posted with it, and removed from the app once GitHub has them. The review
 * answers the request for the user's review, unless it's only a comment and the user keeps those awaiting.
 */
class SubmitPullRequestReview
{
    public function __construct(
        private readonly GithubClient $github,
        private readonly AppSettings $settings,
    ) {}

    /**
     * @param  Collection<int, ReviewFinding>  $findings
     * @param  Collection<int, PendingReviewComment>|null  $pendingComments
     */
    public function handle(PullRequest $pullRequest, SubmitReviewEvent $event, ?string $body, Collection $findings, ?Collection $pendingComments = null): void
    {
        $pendingComments ??= new Collection;
        // Never post a finding twice.
        $findings = $findings->filter(fn (ReviewFinding $finding): bool => $finding->posted_at === null);
        $repository = $pullRequest->repository->full_name;
        $inline = $findings->filter(fn (ReviewFinding $finding): bool => $finding->path !== null && $finding->line !== null);
        $general = $findings->diff($inline);

        $reviewBody = collect([$body, ...$general->map(fn (ReviewFinding $finding): string => $finding->toCommentBody())])
            ->filter()
            ->implode("\n\n---\n\n");

        try {
            $review = $this->github->submitReview($repository, $pullRequest->number, $event, $reviewBody, [
                ...$pendingComments->map(fn (PendingReviewComment $comment): array => $comment->toReviewComment())->values()->all(),
                ...$inline->map(fn (ReviewFinding $finding): array => [
                    'path' => (string) $finding->path,
                    'line' => (int) $finding->line,
                    'body' => $finding->toCommentBody(),
                ])->values()->all(),
            ]);
        } catch (RequestException $exception) {
            if (($inline->isEmpty() && $pendingComments->isEmpty()) || ! GithubClient::isUnprocessable($exception)) {
                throw $exception;
            }

            // A line is outside the diff (for example after new commits), so put every comment in the review body instead.
            $reviewBody = collect([
                $body,
                ...$pendingComments->map(fn (PendingReviewComment $comment): string => "`{$comment->path}:{$comment->line}`\n\n{$comment->body}"),
                ...$findings->map(fn (ReviewFinding $finding): string => ($finding->path ? "`{$finding->path}:{$finding->line}`\n\n" : '').$finding->toCommentBody()),
            ])
                ->filter()
                ->implode("\n\n---\n\n");
            $review = $this->github->submitReview($repository, $pullRequest->number, $event, $reviewBody);
        }

        PendingReviewComment::query()->whereKey($pendingComments->modelKeys())->delete();

        $findings->each(fn (ReviewFinding $finding) => $finding->update([
            'posted_at' => now(),
            'github_comment_url' => $review['html_url'] ?? null,
            'status' => $finding->status === FindingStatus::New ? FindingStatus::Read : $finding->status,
        ]));

        // A comment that is kept awaiting isn't an answer, so an earlier approval, change request or dismissed review
        // stands as it was: its time and commit aren't this comment's.
        $leavesEarlierVerdictAsItWas = $event === SubmitReviewEvent::Comment
            && $this->settings->keepsAwaitingAfterComments()
            && ! in_array($pullRequest->my_review_state, [null, ReviewState::Commented], true);

        $pullRequest->update([
            'my_review_state' => match ($event) {
                SubmitReviewEvent::Approve => ReviewState::Approved,
                SubmitReviewEvent::RequestChanges => ReviewState::ChangesRequested,
                SubmitReviewEvent::Comment => $pullRequest->my_review_state ?? ReviewState::Commented,
            },
            ...($leavesEarlierVerdictAsItWas ? [] : [
                'my_review_submitted_at' => now(),
                'my_review_commit_sha' => $pullRequest->head_sha,
            ]),
            ...($event === SubmitReviewEvent::Comment && $this->settings->keepsAwaitingAfterComments() ? [] : [
                'is_review_requested_from_me' => false,
                'is_review_requested_directly' => false,
                'requested_via_teams' => [],
            ]),
        ]);
    }
}
