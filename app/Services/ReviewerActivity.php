<?php

namespace App\Services;

use App\Enums\ReviewState;
use App\Models\PullRequest;
use Illuminate\Support\Collection;

/**
 * The user's own reviewing in tracked repositories: when their review was asked for, the reviews they submitted, and
 * how long a request usually waits for them. It goes by each pull request's latest request and latest review, which
 * is what PRism keeps.
 *
 * @phpstan-type Review array{at: string, state: string}
 * @phpstan-type Totals array{requests: int, reviews: int, approved: int, changes_requested: int, commented: int, typical_time_to_review_ms: int|null}
 */
class ReviewerActivity
{
    /**
     * The verdicts a submitted review can have, in the order they are shown.
     */
    private const VERDICTS = [ReviewState::Approved, ReviewState::ChangesRequested, ReviewState::Commented];

    /**
     * What happened in the last $days days: totals, when each review request arrived and each review the user
     * submitted (both oldest first, for the page to add up per day in the user's own time zone).
     *
     * @return array{totals: Totals, requests: list<string>, reviews: list<Review>}
     */
    public function summary(int $days): array
    {
        $since = now()->subDays($days);

        $requested = PullRequest::query()
            ->where('is_authored_by_me', false)
            ->where('review_requested_at', '>=', $since)
            ->oldest('review_requested_at')
            ->get(['id', 'review_requested_at']);
        $reviewed = PullRequest::query()
            ->where('is_authored_by_me', false)
            ->where('my_review_submitted_at', '>=', $since)
            ->whereIn('my_review_state', self::VERDICTS)
            ->oldest('my_review_submitted_at')
            ->get(['id', 'my_review_state', 'my_review_submitted_at', 'review_requested_at']);

        return [
            'totals' => [
                'requests' => $requested->count(),
                'reviews' => $reviewed->count(),
                'approved' => $reviewed->where('my_review_state', ReviewState::Approved)->count(),
                'changes_requested' => $reviewed->where('my_review_state', ReviewState::ChangesRequested)->count(),
                'commented' => $reviewed->where('my_review_state', ReviewState::Commented)->count(),
                'typical_time_to_review_ms' => $this->typicalTimeToReview($reviewed->toBase()),
            ],
            'requests' => $requested->toBase()
                ->map(fn (PullRequest $pullRequest): string => (string) $pullRequest->review_requested_at?->toIso8601String())
                ->all(),
            'reviews' => $reviewed->toBase()
                ->map(fn (PullRequest $pullRequest): array => [
                    'at' => (string) $pullRequest->my_review_submitted_at?->toIso8601String(),
                    'state' => (string) $pullRequest->my_review_state?->value,
                ])
                ->all(),
        ];
    }

    /**
     * The middle of how long the user's reviews came after they were asked for. A review with no request before it,
     * such as one the user gave unasked, has nothing to measure.
     *
     * @param  Collection<int, PullRequest>  $reviewed
     */
    private function typicalTimeToReview(Collection $reviewed): ?int
    {
        $waits = $reviewed
            ->filter(fn (PullRequest $pullRequest): bool => $pullRequest->review_requested_at !== null
                && $pullRequest->my_review_submitted_at !== null
                && $pullRequest->review_requested_at->lte($pullRequest->my_review_submitted_at))
            ->map(fn (PullRequest $pullRequest): int => (int) $pullRequest->review_requested_at?->diffInMilliseconds($pullRequest->my_review_submitted_at));

        return $waits->isEmpty() ? null : (int) round((float) $waits->median());
    }
}
