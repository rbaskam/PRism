<?php

namespace App\Services\Github;

use App\Enums\ReviewState;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Services\AppSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns a GitHub GraphQL pull request node into attributes for the PullRequest model,
 * working out how the connected user is involved along the way.
 */
class PullRequestMapper
{
    public function __construct(private readonly AppSettings $settings) {}

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public function attributes(array $node, GithubAccount $account): array
    {
        $myLogin = $account->login;
        $isAuthoredByMe = strcasecmp($node['author']['login'] ?? '', $myLogin) === 0;
        $requestedReviewers = $this->withoutRequestsAnsweredByMe($this->requestedReviewers($node), $node, $account);
        // GitHub doesn't let you review your own pull request, so a request sent to one of your teams (e.g. by
        // CODEOWNERS) isn't one for you.
        $requestsForMe = $isAuthoredByMe ? [] : [...$requestedReviewers, ...$this->requestsAnsweredOnlyByComments($node, $account, $requestedReviewers)];
        $myTeams = collect($requestsForMe)
            ->where('type', 'team')
            ->filter(fn (array $reviewer): bool => $this->isMe($reviewer, $account))
            ->map(fn (array $reviewer): string => "{$reviewer['organization']}/{$reviewer['slug']}")
            ->values()
            ->all();
        $isRequestedDirectly = collect($requestsForMe)
            ->contains(fn (array $reviewer): bool => $reviewer['type'] === 'user' && $this->isMe($reviewer, $account));
        $myReview = $this->myLatestReview($node, $myLogin);

        // With "keep awaiting until I approve or request changes" on, a comment doesn't answer a dismissed review either.
        if ($this->settings->keepsAwaitingAfterComments() && ReviewState::tryFrom($myReview['state'] ?? '') === ReviewState::Commented) {
            $myReview = $this->myLatestDismissedReview($node, $myLogin) ?? $myReview;
        }

        $isOpen = $node['state'] === 'OPEN';
        // GitHub dismisses a review when new commits make it stale (or a maintainer dismisses it) without asking for a
        // new one, so the pull request waits on the user again. So does a review they started and haven't submitted.
        $isMyReviewDismissed = ReviewState::tryFrom($myReview['state'] ?? '') === ReviewState::Dismissed;
        $hasMyPendingReview = $isOpen && ! $isAuthoredByMe && collect($this->nodes($node, 'pendingReviews'))
            ->contains(fn (array $review): bool => strcasecmp($review['author']['login'] ?? '', $myLogin) === 0);

        $attributes = [
            'node_id' => $node['id'],
            'number' => $node['number'],
            'title' => $node['title'],
            'html_url' => $node['url'],
            'state' => $isOpen ? PullRequest::STATE_OPEN : PullRequest::STATE_CLOSED,
            'is_draft' => (bool) $node['isDraft'],
            'author_login' => $node['author']['login'] ?? null,
            'author_avatar_url' => $node['author']['avatarUrl'] ?? null,
            'head_ref' => $node['headRefName'],
            'base_ref' => $node['baseRefName'],
            'head_sha' => $node['headRefOid'],
            // Left unknown when GitHub didn't say: PRism then pushes nothing for the pull request (see codeChangeRefusal()).
            'is_cross_repository' => isset($node['isCrossRepository']) ? (bool) $node['isCrossRepository'] : null,
            'head_repository' => $node['headRepository']['nameWithOwner'] ?? null,
            'maintainer_can_modify' => (bool) ($node['maintainerCanModify'] ?? false),
            'additions' => $node['additions'],
            'deletions' => $node['deletions'],
            'changed_files' => $node['changedFiles'],
            'comments_count' => $node['comments']['totalCount'] ?? 0,
            'review_decision' => $node['reviewDecision'] ?? $this->reviewDecisionFromReviews($node),
            'checks_state' => $node['commits']['nodes'][0]['commit']['statusCheckRollup']['state'] ?? null,
            'mergeable' => $node['mergeable'],
            'my_review_state' => $myReview['state'] ?? null,
            'my_review_submitted_at' => isset($myReview['submittedAt']) ? Carbon::parse($myReview['submittedAt']) : null,
            'my_review_commit_sha' => $myReview['commit']['oid'] ?? null,
            // GitHub keeps review requests on closed pull requests. They no longer need anyone, but they are why the
            // pull request stays among the user's recently closed ones (see PullRequest::scopeInvolvingMe()).
            'is_review_requested_from_me' => $isOpen && ($isRequestedDirectly || $myTeams !== [] || $isMyReviewDismissed || $hasMyPendingReview),
            'is_review_requested_directly' => $isRequestedDirectly,
            'requested_via_teams' => $myTeams,
            'answered_team_requests' => $isAuthoredByMe ? [] : $this->answeredTeamRequests($node, $account, $requestsForMe),
            'requested_reviewers' => $requestedReviewers,
            'labels' => collect($this->nodes($node, 'labels'))->map(fn (array $label): array => [
                'name' => $label['name'],
                'color' => $label['color'],
            ])->all(),
            'is_authored_by_me' => $isAuthoredByMe,
            'is_assigned_to_me' => collect($this->nodes($node, 'assignees'))
                ->contains(fn (array $assignee): bool => strcasecmp($assignee['login'], $myLogin) === 0),
            'has_my_pending_review' => $hasMyPendingReview,
            'github_created_at' => Carbon::parse($node['createdAt']),
            'github_updated_at' => Carbon::parse($node['updatedAt']),
            'closed_at' => isset($node['closedAt']) ? Carbon::parse($node['closedAt']) : null,
            'merged_at' => isset($node['mergedAt']) ? Carbon::parse($node['mergedAt']) : null,
            'synced_at' => now(),
        ];

        if (array_key_exists('bodyHTML', $node)) {
            $attributes['body_html'] = $node['bodyHTML'];
        }

        // GitHub's search only covers open pull requests, so a closed one keeps what was known when it was open.
        if ($isOpen) {
            $attributes['is_mentioned'] = $this->isAmong($node, $account->mentioned_in);
            $attributes['has_my_comments'] = $this->isAmong($node, $account->commented_in);
        }

        // GitHub only sends a pull request's latest review requests, so one that has scrolled out of them keeps the
        // time PRism already recorded.
        $reviewRequestedAt = $isAuthoredByMe ? null : $this->reviewLastRequestedAt($node, $account);

        if ($reviewRequestedAt !== null) {
            $attributes['review_requested_at'] = $reviewRequestedAt;
        }

        return $attributes;
    }

    /**
     * When the user, or one of their teams, was last asked to review, whether or not they have answered since.
     *
     * @param  array<string, mixed>  $node
     */
    private function reviewLastRequestedAt(array $node, GithubAccount $account): ?Carbon
    {
        return $this->latestEventPerReviewer($node, 'reviewRequestedEvents')
            ->filter(fn (array $event): bool => $this->isMe($event['reviewer'], $account))
            ->pluck('at')
            ->sort()
            ->last();
    }

    /**
     * Since when GitHub itself has listed an unanswered review request for the user or one of their teams, or null when
     * it lists none. Requests kept awaiting after a comment (see requestsAnsweredOnlyByComments()) don't count, since
     * the user has already seen them.
     *
     * GitHub only sends the latest request events. A request that isn't among them counts as made with the user's last
     * review, because GitHub drops their request once they review, or with the pull request when they haven't yet.
     *
     * @param  array<string, mixed>  $node
     */
    public function requestedOnGithubSince(array $node, GithubAccount $account): ?Carbon
    {
        if ($node['state'] !== 'OPEN' || strcasecmp($node['author']['login'] ?? '', $account->login) === 0) {
            return null;
        }

        $lastRequestedAt = $this->latestEventPerReviewer($node, 'reviewRequestedEvents');
        $myLastReviewAt = collect($this->nodes($node, 'latestReviews'))
            ->filter(fn (array $review): bool => strcasecmp($review['author']['login'] ?? '', $account->login) === 0)
            ->max('submittedAt');
        $earliest = Carbon::parse($myLastReviewAt ?? $node['createdAt']);

        return collect($this->withoutRequestsAnsweredByMe($this->requestedReviewers($node), $node, $account))
            ->filter(fn (array $reviewer): bool => $this->isMe($reviewer, $account))
            ->map(fn (array $reviewer): Carbon => $lastRequestedAt->get($this->reviewerKey($reviewer))['at'] ?? $earliest)
            ->sort()
            ->first();
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<array{type: string, login?: string, organization?: string, slug?: string, name?: string}>
     */
    private function requestedReviewers(array $node): array
    {
        return collect($this->nodes($node, 'reviewRequests'))
            ->pluck('requestedReviewer')
            ->filter()
            ->map($this->reviewer(...))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $reviewer
     * @return array{type: string, login?: string, organization?: string, slug?: string, name?: string}|null
     */
    private function reviewer(array $reviewer): ?array
    {
        return match ($reviewer['__typename']) {
            'User' => ['type' => 'user', 'login' => $reviewer['login']],
            'Team' => [
                'type' => 'team',
                'organization' => $reviewer['organization']['login'],
                'slug' => $reviewer['slug'],
                'name' => $reviewer['name'],
            ],
            default => null,
        };
    }

    /**
     * Leave out requests for the user, or one of their teams, made before the user last answered one. GitHub drops a
     * request once it is answered, but keeps listing it for a few seconds afterwards, which would put a pull request
     * the user has just approved back in their queue. A request made after the review is a re-request and stays.
     *
     * @param  list<array{type: string, login?: string, organization?: string, slug?: string, name?: string}>  $requestedReviewers
     * @param  array<string, mixed>  $node
     * @return list<array{type: string, login?: string, organization?: string, slug?: string, name?: string}>
     */
    private function withoutRequestsAnsweredByMe(array $requestedReviewers, array $node, GithubAccount $account): array
    {
        $myLastAnswerAt = $this->lastAnswerAt($node, fn (string $login): bool => strcasecmp($login, $account->login) === 0);

        if ($myLastAnswerAt === null) {
            return $requestedReviewers;
        }

        $lastRequestedAt = $this->latestEventPerReviewer($node, 'reviewRequestedEvents')->map(fn (array $event): Carbon => $event['at']);

        return array_values(array_filter($requestedReviewers, fn (array $reviewer): bool => ! (
            $this->isMe($reviewer, $account)
            && $lastRequestedAt->has($this->reviewerKey($reviewer))
            && $lastRequestedAt->get($this->reviewerKey($reviewer))->lt($myLastAnswerAt)
        )));
    }

    /**
     * With "keep awaiting until I approve or request changes" on, the requests for the user or their teams that
     * GitHub dropped after a comment: they still wait on an approval or a change request. The user's own verdict
     * answers any of them, anyone's answers a team's, and a request the author took back stays dropped.
     *
     * @param  array<string, mixed>  $node
     * @param  list<array{type: string, login?: string, organization?: string, slug?: string, name?: string}>  $listedRequests
     * @return list<array{type: string, login?: string, organization?: string, slug?: string, name?: string}>
     */
    private function requestsAnsweredOnlyByComments(array $node, GithubAccount $account, array $listedRequests): array
    {
        if (! $this->settings->keepsAwaitingAfterComments() || $node['state'] !== 'OPEN') {
            return [];
        }

        $listed = collect($listedRequests)->map($this->reviewerKey(...));
        $lastRemovedAt = $this->latestEventPerReviewer($node, 'reviewRequestRemovedEvents')->map(fn (array $event): Carbon => $event['at']);
        $myLastVerdictAt = $this->lastAnswerAt($node, fn (string $login): bool => strcasecmp($login, $account->login) === 0);
        $othersLastVerdictAt = $this->lastAnswerAt($node, fn (string $login): bool => strcasecmp($login, $account->login) !== 0);

        return $this->latestEventPerReviewer($node, 'reviewRequestedEvents')
            ->filter(fn (array $event, string $key): bool => $this->isMe($event['reviewer'], $account)
                && ! $listed->contains($key)
                && ! ($lastRemovedAt->get($key)?->gte($event['at']) ?? false)
                && ! ($myLastVerdictAt?->gt($event['at']) ?? false)
                && ! ($event['reviewer']['type'] === 'team' && ($othersLastVerdictAt?->gt($event['at']) ?? false)))
            ->pluck('reviewer')
            ->values()
            ->all();
    }

    /**
     * The user's teams ("org/slug") that were asked to review and no longer are, because someone answered: GitHub
     * drops a team's request as soon as any member reviews. A request the author took back doesn't count.
     *
     * @param  array<string, mixed>  $node
     * @param  list<array{type: string, login?: string, organization?: string, slug?: string, name?: string}>  $openRequests
     * @return list<string>
     */
    private function answeredTeamRequests(array $node, GithubAccount $account, array $openRequests): array
    {
        $open = collect($openRequests)->map($this->reviewerKey(...));
        $lastRemovedAt = $this->latestEventPerReviewer($node, 'reviewRequestRemovedEvents')->map(fn (array $event): Carbon => $event['at']);

        return $this->latestEventPerReviewer($node, 'reviewRequestedEvents')
            ->filter(fn (array $event, string $key): bool => $event['reviewer']['type'] === 'team'
                && $this->isMe($event['reviewer'], $account)
                && ! $open->contains($key)
                && ! ($lastRemovedAt->get($key)?->gte($event['at']) ?? false))
            ->map(fn (array $event): string => "{$event['reviewer']['organization']}/{$event['reviewer']['slug']}")
            ->values()
            ->all();
    }

    /**
     * When the latest review that answers a review request was submitted, among reviews by the logins given. With
     * "keep awaiting until I approve or request changes" on, comments don't count.
     *
     * @param  array<string, mixed>  $node
     * @param  callable(string): bool  $byLogin
     */
    private function lastAnswerAt(array $node, callable $byLogin): ?Carbon
    {
        $countsComments = ! $this->settings->keepsAwaitingAfterComments();

        return collect([...$this->nodes($node, 'latestOpinionatedReviews'), ...$this->nodes($node, 'latestReviews')])
            ->filter(fn (array $review): bool => $byLogin($review['author']['login'] ?? '')
                && isset($review['submittedAt'])
                && match (ReviewState::tryFrom($review['state'])) {
                    ReviewState::Pending, null => false,
                    ReviewState::Commented => $countsComments,
                    default => true,
                })
            ->map(fn (array $review): Carbon => Carbon::parse($review['submittedAt']))
            ->sort()
            ->last();
    }

    /**
     * The latest review request event (requested or removed) for each reviewer, keyed by reviewerKey().
     *
     * @param  array<string, mixed>  $node
     * @return Collection<string, array{reviewer: array{type: string, login?: string, organization?: string, slug?: string, name?: string}, at: Carbon}>
     */
    private function latestEventPerReviewer(array $node, string $connection): Collection
    {
        return collect($this->nodes($node, $connection))
            ->filter(fn (array $event): bool => isset($event['createdAt'], $event['requestedReviewer']))
            ->map(fn (array $event): array => ['reviewer' => $this->reviewer($event['requestedReviewer']), 'at' => Carbon::parse($event['createdAt'])])
            ->filter(fn (array $event): bool => $event['reviewer'] !== null)
            ->sortBy('at')
            ->keyBy(fn (array $event): string => $this->reviewerKey($event['reviewer']));
    }

    /**
     * Whether a requested reviewer is the connected user, or a team they belong to.
     *
     * @param  array{type: string, login?: string, organization?: string, slug?: string, name?: string}  $reviewer
     */
    private function isMe(array $reviewer, GithubAccount $account): bool
    {
        return $reviewer['type'] === 'user'
            ? strcasecmp($reviewer['login'] ?? '', $account->login) === 0
            : $account->isMemberOfTeam($reviewer['organization'] ?? '', $reviewer['slug'] ?? '');
    }

    /**
     * @param  array{type: string, login?: string, organization?: string, slug?: string, name?: string}  $reviewer
     */
    private function reviewerKey(array $reviewer): string
    {
        return strtolower($reviewer['type'] === 'user'
            ? 'user:'.($reviewer['login'] ?? '')
            : 'team:'.($reviewer['organization'] ?? '').'/'.($reviewer['slug'] ?? ''));
    }

    /**
     * GitHub only gives a review decision when the base branch requires reviews. Without one, go by each reviewer's
     * latest approval or change request, as GitHub's reviewers list does: a change request outweighs approvals, and a
     * dismissed review counts for nothing.
     *
     * @param  array<string, mixed>  $node
     */
    private function reviewDecisionFromReviews(array $node): ?string
    {
        $states = collect($this->nodes($node, 'latestOpinionatedReviews'))
            ->map(fn (array $review): ?ReviewState => ReviewState::tryFrom($review['state'] ?? ''));

        return match (true) {
            $states->contains(ReviewState::ChangesRequested) => ReviewState::ChangesRequested->value,
            $states->contains(ReviewState::Approved) => ReviewState::Approved->value,
            default => null,
        };
    }

    /**
     * The user's latest review that was dismissed. GitHub leaves dismissed reviews out of its latest reviews once the
     * user comments again, so they come from the timeline.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private function myLatestDismissedReview(array $node, string $myLogin): ?array
    {
        return collect($this->nodes($node, 'reviewDismissedEvents'))
            ->pluck('review')
            ->filter(fn (mixed $review): bool => is_array($review)
                && isset($review['submittedAt'])
                && strcasecmp($review['author']['login'] ?? '', $myLogin) === 0)
            ->sortBy(fn (array $review): string => Carbon::parse($review['submittedAt'])->toIso8601String())
            ->map(fn (array $review): array => [...$review, 'state' => ReviewState::Dismissed->value])
            ->last();
    }

    /**
     * Whether the pull request is one of the given ones, found by GitHub's search (see RefreshGithubAccount).
     *
     * @param  array<string, mixed>  $node
     * @param  list<string>|null  $urls
     */
    private function isAmong(array $node, ?array $urls): bool
    {
        return collect($urls ?? [])->contains(fn (string $url): bool => strcasecmp($url, (string) $node['url']) === 0);
    }

    /**
     * Prefer the user's latest approval or change request, falling back to their latest comment-only review.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private function myLatestReview(array $node, string $myLogin): ?array
    {
        $findMine = fn (string $connection): ?array => collect($this->nodes($node, $connection))
            ->first(fn (array $review): bool => strcasecmp($review['author']['login'] ?? '', $myLogin) === 0
                && ReviewState::tryFrom($review['state']) !== ReviewState::Pending);

        return $findMine('latestOpinionatedReviews') ?? $findMine('latestReviews');
    }

    /**
     * The nodes of a GraphQL connection, e.g. $node['labels']['nodes'].
     *
     * @param  array<string, mixed>  $node
     * @return list<array<string, mixed>>
     */
    private function nodes(array $node, string $connection): array
    {
        $nodes = $node[$connection]['nodes'] ?? [];

        return is_array($nodes) ? array_values(array_filter($nodes, 'is_array')) : [];
    }
}
