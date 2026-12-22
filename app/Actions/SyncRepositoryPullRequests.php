<?php

namespace App\Actions;

use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\Github\GithubClient;
use App\Services\Github\GithubException;
use App\Services\Github\PullRequestMapper;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pulls a repository's open pull requests from GitHub and closes any that are no longer open, noting which were merged.
 * A repository that was renamed on GitHub takes its new name.
 */
class SyncRepositoryPullRequests
{
    public function __construct(
        private readonly GithubClient $github,
        private readonly PullRequestMapper $mapper,
    ) {}

    /**
     * Returns the pull requests that are ready for review and newly need the user's, and the ones someone else opened
     * since the last sync. Neither includes the ones that were already there when the user started tracking the
     * repository.
     *
     * @return array{newly_requested: Collection<int, PullRequest>, newly_opened: Collection<int, PullRequest>}
     */
    public function handle(Repository $repository, GithubAccount $account): array
    {
        $isFirstSync = $repository->synced_at === null;
        $seenIds = [];
        $newlyRequested = collect();
        $newlyOpened = collect();
        $onGithub = $this->github->openPullRequests($repository->owner, $repository->name);

        if ($onGithub['full_name'] !== null && $onGithub['html_url'] !== null) {
            $repository->takeNameFromGithub($onGithub['full_name'], $onGithub['html_url']);
        }

        foreach ($onGithub['pull_requests'] as $node) {
            $pullRequest = $repository->pullRequests()->updateOrCreate(
                ['number' => $node['number']],
                $this->mapper->attributes($node, $account),
            );

            $seenIds[] = $pullRequest->id;
            $isRequestHandled = $this->handleReviewRequest($pullRequest, $node, $account);

            if ($isFirstSync) {
                continue;
            }

            if ($isRequestHandled) {
                $newlyRequested->push($pullRequest);
            }

            if ($pullRequest->wasRecentlyCreated && ! $pullRequest->is_authored_by_me) {
                $newlyOpened->push($pullRequest);
            }
        }

        $this->closeThoseNoLongerOpen($repository->pullRequests()->open()->whereNotIn('id', $seenIds)->get());

        $repository->update(['synced_at' => now()]);

        return ['newly_requested' => $newlyRequested, 'newly_opened' => $newlyOpened];
    }

    /**
     * Note that a sync saw the review request GitHub lists for the user, and tell whether this was the first to. A
     * draft's request counts once the draft is ready for review. The user's lists can't tell: they also count a review
     * GitHub dismissed as awaiting, and opening the pull request can bring in its request before a sync does.
     *
     * @param  array<string, mixed>  $node
     */
    private function handleReviewRequest(PullRequest $pullRequest, array $node, GithubAccount $account): bool
    {
        if ($pullRequest->is_review_request_handled || $pullRequest->is_draft || ! $this->mapper->isRequestedOnGithub($node, $account)) {
            return false;
        }

        return $pullRequest->update(['is_review_request_handled' => true]);
    }

    /**
     * Close pull requests that left the open list, asking GitHub whether each one was merged or closed. One that
     * GitHub still reports as open (it moved while the list was being paged through) is left for the next sync. When
     * GitHub can't be asked, they are closed now and show as closed rather than merged.
     *
     * @param  Collection<int, PullRequest>  $pullRequests
     */
    private function closeThoseNoLongerOpen(Collection $pullRequests): void
    {
        if ($pullRequests->isEmpty()) {
            return;
        }

        try {
            $states = $this->github->pullRequestStates($pullRequests->pluck('node_id')->all());
        } catch (RequestException|ConnectionException|GithubException $exception) {
            report($exception);
            $states = [];
        }

        foreach ($pullRequests as $pullRequest) {
            $state = $states[$pullRequest->node_id] ?? null;

            if ($state !== null && $state['state'] === 'OPEN') {
                continue;
            }

            $pullRequest->update([
                'state' => PullRequest::STATE_CLOSED,
                'closed_at' => isset($state['closed_at']) ? Carbon::parse($state['closed_at']) : now(),
                'merged_at' => isset($state['merged_at']) ? Carbon::parse($state['merged_at']) : null,
                'is_review_requested_from_me' => false,
                'is_review_request_handled' => false,
            ]);
        }
    }
}
