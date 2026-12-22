<?php

namespace App\Actions;

use App\Models\GithubAccount;
use App\Models\Repository;
use App\Services\Github\GithubClient;

/**
 * Refreshes the teams the user belongs to (so team review requests are recognised), finds review requests in
 * repositories the user is not tracking yet, and finds the open pull requests that mention the user or that they
 * commented on, which the next sync of each repository marks.
 */
class RefreshGithubAccount
{
    public function __construct(private readonly GithubClient $github) {}

    public function handle(GithubAccount $account): void
    {
        $account->update([
            'teams' => $this->github->teams(),
            'teams_synced_at' => now(),
            'untracked_review_requests' => Repository::onlyUntracked($this->github->repositoriesWithReviewRequests()),
            'mentioned_in' => $this->github->openPullRequestUrls('mentions:@me'),
            'commented_in' => $this->github->openPullRequestUrls('commenter:@me'),
        ]);
    }
}
