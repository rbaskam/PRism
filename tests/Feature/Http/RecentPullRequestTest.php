<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\PullRequest;
use App\Models\Repository;
use Inertia\Testing\AssertableInertia as Assert;

it('remembers when a pull request is opened, but not when the page reloads in the background', function () {
    onboardedAccount();
    $this->travelTo(now()->startOfMinute());
    $pullRequest = PullRequest::factory()->create();

    $this->get(route('pull-requests.show', $pullRequest))->assertOk();

    expect($pullRequest->fresh()->last_viewed_at?->toIso8601String())->toBe(now()->toIso8601String());

    $this->travel(5)->minutes();
    $this->get(route('pull-requests.show', $pullRequest), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'pull-requests/Show',
        'X-Inertia-Partial-Data' => 'counts',
    ])->assertOk();

    expect($pullRequest->fresh()->last_viewed_at?->toIso8601String())->toBe(now()->subMinutes(5)->toIso8601String());
});

it('shares the most recently opened pull requests in tracked repositories, newest first', function () {
    onboardedAccount();
    $repository = trackedRepository('acme/api');
    $pullRequests = collect(range(1, 6))->map(fn (int $minutesAgo): PullRequest => PullRequest::factory()->for($repository)->create([
        'number' => $minutesAgo,
        'title' => "Viewed {$minutesAgo} minutes ago",
        'last_viewed_at' => now()->subMinutes($minutesAgo),
    ]));
    PullRequest::factory()->for($repository)->create(['last_viewed_at' => null]);
    PullRequest::factory()->for(Repository::factory()->untracked())->create(['last_viewed_at' => now()]);
    $pullRequests[1]->update(['state' => PullRequest::STATE_CLOSED, 'closed_at' => now(), 'merged_at' => now()]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->has('recentPullRequests', PullRequest::RECENTLY_VIEWED_LIMIT)
        ->where('recentPullRequests.0', [
            'id' => $pullRequests[0]->id,
            'reference' => 'acme/api#1',
            'number' => 1,
            'repository' => 'api',
            'title' => 'Viewed 1 minutes ago',
            'state' => 'open',
            'is_draft' => false,
            'merged_at' => null,
            'has_unseen_findings' => false,
            'added_at' => $pullRequests[0]->github_created_at->toIso8601String(),
        ])
        ->where('recentPullRequests.1.state', 'closed')
        ->where('recentPullRequests.1.merged_at', fn (?string $mergedAt) => $mergedAt !== null)
        ->where('recentPullRequests.4.reference', 'acme/api#5'));
});

it('clears the recently viewed list without touching the pull requests', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['last_viewed_at' => now()]);

    $response = $this->deleteJson(route('recent-pull-requests.destroy'));

    $response->assertNoContent();
    expect($pullRequest->fresh())->not->toBeNull()
        ->last_viewed_at->toBeNull();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('recentPullRequests', []));
});

it('points out new AI findings in lists until the pull request is opened', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->awaitingMyReview()->create([
        'last_viewed_at' => now()->subHour(),
        'unseen_findings_at' => now(),
    ]);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('pullRequests.0.has_unseen_findings', true)
        ->where('recentPullRequests.0.has_unseen_findings', true));

    $this->get(route('pull-requests.show', $pullRequest))->assertOk();

    expect($pullRequest->fresh()->hasUnseenFindings())->toBeFalse();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('pullRequests.0.has_unseen_findings', false)
        ->where('recentPullRequests.0.has_unseen_findings', false));
});

it('counts new AI findings as seen when they load on the open pull request, but not on other background reloads', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['unseen_findings_at' => now()]);
    $reload = fn (string $props) => $this->get(route('pull-requests.show', $pullRequest), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'pull-requests/Show',
        'X-Inertia-Partial-Data' => $props,
    ])->assertOk();

    $reload('counts,recentPullRequests');

    expect($pullRequest->fresh())
        ->hasUnseenFindings()->toBeTrue()
        ->last_viewed_at->toBeNull();

    $reload('reviewRuns,findings,pullRequest');

    expect($pullRequest->fresh())
        ->hasUnseenFindings()->toBeFalse()
        ->last_viewed_at->toBeNull();
});

it('counts new AI findings as seen when everything but the files and conversation reloads', function (string $except, bool $isUnseen) {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['unseen_findings_at' => now()]);

    $this->get(route('pull-requests.show', $pullRequest), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'pull-requests/Show',
        'X-Inertia-Partial-Except' => $except,
    ])->assertOk();

    expect($pullRequest->fresh()->hasUnseenFindings())->toBe($isUnseen);
})->with([
    'the findings load too' => ['files,conversation', false],
    'the findings are left out' => ['files,conversation,findings', true],
]);

it('shares the open pull requests that came to involve the user in the last week, newest first', function () {
    $this->freezeTime();
    onboardedAccount();
    $repository = trackedRepository('acme/api');
    $requested = PullRequest::factory()->for($repository)->awaitingMyReview()->create([
        'number' => 7,
        'title' => 'Add rate limiting',
        'github_created_at' => now()->subMonth(),
        'review_requested_at' => now()->subHour(),
    ]);
    $opened = PullRequest::factory()->for($repository)->authoredByMe()->create(['github_created_at' => now()->subDays(2)]);
    PullRequest::factory()->for($repository)->awaitingMyReview()->create(['github_created_at' => now()->subMonth(), 'review_requested_at' => now()->subDays(8)]);
    PullRequest::factory()->for($repository)->create(['github_created_at' => now()->subMinute()]);
    PullRequest::factory()->for($repository)->awaitingMyReview()->closed()->create(['review_requested_at' => now()]);
    PullRequest::factory()->for(Repository::factory()->untracked())->awaitingMyReview()->create(['review_requested_at' => now()]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->has('recentlyAddedPullRequests', 2)
        ->where('recentlyAddedPullRequests.0', [
            'id' => $requested->id,
            'reference' => 'acme/api#7',
            'number' => 7,
            'repository' => 'api',
            'title' => 'Add rate limiting',
            'state' => 'open',
            'is_draft' => false,
            'merged_at' => null,
            'has_unseen_findings' => false,
            'added_at' => now()->subHour()->toIso8601String(),
        ])
        ->where('recentlyAddedPullRequests.1.id', $opened->id));
});

it('shares no more recently added pull requests than the sidebar shows', function () {
    onboardedAccount();
    PullRequest::factory()->count(PullRequest::RECENTLY_ADDED_LIMIT + 1)->for(trackedRepository('acme/api'))->awaitingMyReview()->create(['review_requested_at' => now()]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page->has('recentlyAddedPullRequests', PullRequest::RECENTLY_ADDED_LIMIT));
});
