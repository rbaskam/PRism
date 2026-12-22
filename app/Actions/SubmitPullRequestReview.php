<?php

namespace App\Actions;

use App\Enums\ReviewState;
use App\Enums\SubmitReviewEvent;
use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Services\AppSettings;
use App\Services\Github\CommentedCode;
use App\Services\Github\DiffLines;
use App\Services\Github\GithubClient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Approves, requests changes on, or comments on a pull request, optionally attaching findings as inline comments.
 * The user's pending comments on lines are posted with it, and removed from the app once GitHub has them. The review
 * answers the request for the user's review, unless it's only a comment and the user keeps those awaiting.
 *
 * A review's comments all have their lines numbered in the review's own commit. Comments and findings from an earlier
 * commit are therefore posted on that one, or new commits would put them on other code.
 *
 * @phpstan-type InlineComment array{path: string, line: int, body: string, side?: string, start_line?: int, start_side?: string}
 */
class SubmitPullRequestReview
{
    public function __construct(
        private readonly GithubClient $github,
        private readonly AppSettings $settings,
        private readonly CommentedCode $code,
    ) {}

    /**
     * $commitSha is the commit the user looked at, or the last one PRism synced when it isn't given.
     *
     * @param  Collection<int, ReviewFinding>  $findings
     * @param  Collection<int, PendingReviewComment>|null  $pendingComments
     */
    public function handle(PullRequest $pullRequest, SubmitReviewEvent $event, ?string $body, Collection $findings, ?Collection $pendingComments = null, ?string $commitSha = null): void
    {
        $commitSha ??= $pullRequest->head_sha;
        // Never post a finding twice.
        $findings = $findings->reject(fn (ReviewFinding $finding): bool => $finding->isPosted())->loadMissing(['reviewRun', 'lastSeenReviewRun']);
        [$inline, $general] = $findings->partition(fn (ReviewFinding $finding): bool => $finding->path !== null && $finding->line !== null);

        /** @var SupportCollection<int, PendingReviewComment|ReviewFinding> $items */
        $items = collect([...($pendingComments ?? []), ...$inline]);
        [$inReview, $fromEarlierCommits] = $items->partition(fn (PendingReviewComment|ReviewFinding $item): bool => in_array($item->commitSha(), [null, $commitSha], true));
        $inMessage = collect();

        // These go first, so the review itself stays the user's latest one on GitHub.
        foreach ($fromEarlierCommits->groupBy(fn (PendingReviewComment|ReviewFinding $item): string => (string) $item->commitSha()) as $earlierSha => $written) {
            foreach ($this->postOnEarlierCommit($pullRequest, (string) $earlierSha, $written) as $refused) {
                // A force push takes a commit off the pull request, but may leave the code the comment is about as it was.
                $hasSameCode = $commitSha !== null
                    && $this->code->isSameIn($pullRequest->repository->full_name, $refused->toReviewComment(), (string) $earlierSha, $commitSha);

                ($hasSameCode ? $inReview : $inMessage)->push($refused);
            }
        }

        $message = array_values(array_filter([
            $body,
            ...$general->map(fn (ReviewFinding $finding): string => $finding->toCommentBody()),
            ...$inMessage->map(fn (PendingReviewComment|ReviewFinding $item): string => self::asText($item->toReviewComment())),
        ]));
        $comments = array_values($inReview->map(fn (PendingReviewComment|ReviewFinding $item): array => $item->toReviewComment())->all());

        // GitHub refuses an empty comment, which is what's left when every comment was on an earlier commit.
        if ($event !== SubmitReviewEvent::Comment || $message !== [] || $comments !== []) {
            $review = $this->submit($pullRequest, $event, $message, $comments, $commitSha);
            $this->markPosted(collect([...$inReview, ...$general, ...$inMessage]), $review);
        }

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
     * Post what was written about an earlier commit on that commit, as a comment-only review. Returns what GitHub
     * refused: its line isn't in that commit's diff, or a force push took the commit off the pull request.
     *
     * @param  SupportCollection<int, PendingReviewComment|ReviewFinding>  $items
     * @return SupportCollection<int, PendingReviewComment|ReviewFinding>
     */
    private function postOnEarlierCommit(PullRequest $pullRequest, string $commitSha, SupportCollection $items): SupportCollection
    {
        $comments = array_values($items->map(fn (PendingReviewComment|ReviewFinding $item): array => $item->toReviewComment())->all());

        try {
            $review = $this->github->submitReview($pullRequest->repository->full_name, $pullRequest->number, SubmitReviewEvent::Comment, null, $comments, $commitSha);
        } catch (RequestException $exception) {
            return match (true) {
                ! GithubClient::isUnprocessable($exception) => throw $exception,
                // GitHub refuses them all over a single line, so find out which ones it does take.
                $items->count() > 1 => $items->flatMap(fn (PendingReviewComment|ReviewFinding $item): SupportCollection => $this->postOnEarlierCommit($pullRequest, $commitSha, collect([$item]))),
                default => $items,
            };
        }

        // Straight away, so trying again after a failure further on doesn't post them twice.
        $this->markPosted($items, $review);

        return collect();
    }

    /**
     * @param  SupportCollection<int, PendingReviewComment|ReviewFinding>  $items
     * @param  array<string, mixed>  $review  GitHub's answer.
     */
    private function markPosted(SupportCollection $items, array $review): void
    {
        foreach ($items as $item) {
            $item instanceof ReviewFinding ? $item->markPosted($review['html_url'] ?? null) : $item->delete();
        }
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
            $body = implode("\n\n---\n\n", [...$message, ...array_map(self::asText(...), $moved)]);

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
     * A comment for the review's message, saying where it belongs.
     *
     * @param  InlineComment  $comment
     */
    private static function asText(array $comment): string
    {
        $lines = isset($comment['start_line']) ? "{$comment['start_line']}-{$comment['line']}" : $comment['line'];

        return "`{$comment['path']}:{$lines}`\n\n{$comment['body']}";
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
