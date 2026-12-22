<?php

namespace App\Actions;

use App\Enums\FindingStatus;
use App\Enums\ReviewState;
use App\Enums\SubmitReviewEvent;
use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Services\AppSettings;
use App\Services\Github\DiffLines;
use App\Services\Github\GithubClient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\RequestException;

/**
 * Approves, requests changes on, or comments on a pull request, optionally attaching findings as inline comments.
 * The user's pending comments on lines are posted with it, and removed from the app once GitHub has them. The review
 * answers the request for the user's review, unless it's only a comment and the user keeps those awaiting.
 *
 * @phpstan-type InlineComment array{path: string, line: int, body: string, side?: string, start_line?: int, start_side?: string}
 */
class SubmitPullRequestReview
{
    public function __construct(
        private readonly GithubClient $github,
        private readonly AppSettings $settings,
    ) {}

    /**
     * $commitSha is the commit the user looked at, or the last one PRism synced when it isn't given.
     *
     * @param  Collection<int, ReviewFinding>  $findings
     * @param  Collection<int, PendingReviewComment>|null  $pendingComments
     */
    public function handle(PullRequest $pullRequest, SubmitReviewEvent $event, ?string $body, Collection $findings, ?Collection $pendingComments = null, ?string $commitSha = null): void
    {
        $pendingComments ??= new Collection;
        $commitSha ??= $pullRequest->head_sha;
        // Never post a finding twice.
        $findings = $findings->filter(fn (ReviewFinding $finding): bool => $finding->posted_at === null);
        $inline = $findings->filter(fn (ReviewFinding $finding): bool => $finding->path !== null && $finding->line !== null);
        $general = $findings->diff($inline);

        $review = $this->submit(
            $pullRequest,
            $event,
            array_values(array_filter([$body, ...$general->map(fn (ReviewFinding $finding): string => $finding->toCommentBody())])),
            [
                ...$pendingComments->map(fn (PendingReviewComment $comment): array => $comment->toReviewComment())->values()->all(),
                ...$inline->map(fn (ReviewFinding $finding): array => [
                    'path' => (string) $finding->path,
                    'line' => (int) $finding->line,
                    'body' => $finding->toCommentBody(),
                ])->values()->all(),
            ],
            $commitSha,
        );

        PendingReviewComment::query()->whereKey($pendingComments->modelKeys())->delete();

        $findings->each(fn (ReviewFinding $finding) => $finding->update([
            'posted_at' => now(),
            'github_comment_url' => $review['html_url'] ?? null,
            'status' => $finding->status === FindingStatus::New ? FindingStatus::Read : $finding->status,
        ]));

        // A comment doesn't change an earlier approval or change request, on GitHub or here: its time and commit
        // aren't this comment's. A dismissed review also stands when comments are kept awaiting.
        $leavesEarlierVerdictAsItWas = $event === SubmitReviewEvent::Comment && match ($pullRequest->my_review_state) {
            ReviewState::Approved, ReviewState::ChangesRequested => true,
            ReviewState::Dismissed => $this->settings->keepsAwaitingAfterComments(),
            default => false,
        };

        $pullRequest->update([
            // GitHub only takes a review when none of the user's is still pending.
            'has_my_pending_review' => false,
            ...($leavesEarlierVerdictAsItWas ? [] : [
                'my_review_state' => match ($event) {
                    SubmitReviewEvent::Approve => ReviewState::Approved,
                    SubmitReviewEvent::RequestChanges => ReviewState::ChangesRequested,
                    SubmitReviewEvent::Comment => ReviewState::Commented,
                },
                'my_review_submitted_at' => now(),
                'my_review_commit_sha' => $commitSha,
            ]),
            ...($event === SubmitReviewEvent::Comment && $this->settings->keepsAwaitingAfterComments() ? [] : [
                'is_review_requested_from_me' => false,
                'is_review_requested_directly' => false,
                'requested_via_teams' => [],
            ]),
        ]);
    }

    /**
     * Submit the review with its comments on their lines. GitHub refuses the whole review when one line isn't in the
     * diff (for example after new commits), so it is then tried again with only the comments on lines the diff shows,
     * and as a last resort with none. Comments left out of the diff go into the review's message.
     *
     * @param  list<string>  $message
     * @param  list<InlineComment>  $comments
     * @return array<string, mixed>
     */
    private function submit(PullRequest $pullRequest, SubmitReviewEvent $event, array $message, array $comments, ?string $commitSha): array
    {
        $attempts = [$comments];

        while (true) {
            $inline = array_shift($attempts) ?? [];
            $moved = array_filter($comments, fn (array $comment): bool => ! in_array($comment, $inline, true));
            $body = implode("\n\n---\n\n", [
                ...$message,
                ...array_map(fn (array $comment): string => "`{$comment['path']}:{$comment['line']}`\n\n{$comment['body']}", $moved),
            ]);

            try {
                return $this->github->submitReview($pullRequest->repository->full_name, $pullRequest->number, $event, $body, $inline, $commitSha);
            } catch (RequestException $exception) {
                if ($inline === [] || ! GithubClient::isUnprocessable($exception)) {
                    throw $exception;
                }

                if ($inline === $comments) {
                    $inDiff = $this->commentsInDiff($pullRequest, $comments, $commitSha);
                    $attempts = $inDiff === $comments ? [] : [$inDiff];
                }
            }
        }
    }

    /**
     * The comments on lines the saved diff shows; none when the diff of that commit isn't saved.
     *
     * @param  list<InlineComment>  $comments
     * @return list<InlineComment>
     */
    private function commentsInDiff(PullRequest $pullRequest, array $comments, ?string $commitSha): array
    {
        if ($commitSha === null || $pullRequest->files_head_sha !== $commitSha) {
            return [];
        }

        $diff = new DiffLines($pullRequest->files_snapshot['files'] ?? []);

        return array_values(array_filter($comments, $diff->includes(...)));
    }
}
