<?php

use App\Actions\RefreshPullRequest;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\ReviewState;
use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use Database\Factories\PullRequestFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

it('lists open pull requests involving the user in tracked repositories, most recently updated first', function () {
    onboardedAccount();
    $awaiting = PullRequest::factory()->awaitingTeamReview('acme/reviewers')->create(['github_updated_at' => now()->subMinutes(5)]);
    $approved = PullRequest::factory()->approvedByMe()->create(['github_updated_at' => now()->subHours(2)]);
    PullRequest::factory()->create();
    PullRequest::factory()->approvedByMe()->closed()->create(['closed_at' => now()->subDays(20)]);
    PullRequest::factory()->awaitingMyReview()->for(Repository::factory()->untracked())->create();

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->has('pullRequests', 2)
        ->where('pullRequests.0.id', $awaiting->id)
        ->where('pullRequests.0.attention', 'awaiting')
        ->where('pullRequests.0.requested_via_teams', ['acme/reviewers'])
        ->where('pullRequests.1.id', $approved->id)
        ->where('pullRequests.1.attention', 'approved'));
});

it('lists pull requests, in the page and the sidebar, without reading the description, conversation and diff saved from GitHub', function () {
    onboardedAccount();
    PullRequest::factory()->awaitingMyReview()->create(['last_viewed_at' => now()]);
    DB::enableQueryLog();

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 1)
        ->has('recentPullRequests', 1)
        ->has('recentlyAddedPullRequests', 1));
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'from "pull_requests"')))
        ->not->toBeEmpty()
        ->each->not->toMatch('/select \\* from "pull_requests"|"pull_requests"\\.\\*|"body_html"|"conversation"|"files_snapshot"/');
});

it('lists pull requests assigned to the user, mentioning them or that they commented on, without counting them as awaiting', function () {
    onboardedAccount();
    $assigned = PullRequest::factory()->assignedToMe()->create(['github_updated_at' => now()->subMinutes(1)]);
    $mentioning = PullRequest::factory()->mentioningMe()->create(['github_updated_at' => now()->subMinutes(2)]);
    $commented = PullRequest::factory()->commentedOnByMe()->create(['github_updated_at' => now()->subMinutes(3)]);
    PullRequest::factory()->create();

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 3)
        ->where('pullRequests.0.id', $assigned->id)
        ->where('pullRequests.0.attention', 'assigned')
        ->where('pullRequests.1.id', $mentioning->id)
        ->where('pullRequests.1.attention', 'mentioned')
        ->where('pullRequests.2.id', $commented->id)
        ->where('pullRequests.2.attention', 'commented'));
    expect(PullRequest::query()->awaitingMyReview()->exists())->toBeFalse();
});

it('counts someone else\'s open pull request with review comments drafted in PRism as awaiting until they are submitted', function () {
    onboardedAccount();
    $drafted = PullRequest::factory()->create(['github_updated_at' => now()->subMinutes(1)]);
    $mine = PullRequest::factory()->authoredByMe()->create(['github_updated_at' => now()->subMinutes(2)]);
    $closed = PullRequest::factory()->approvedByMe()->closed()->create(['github_updated_at' => now()->subMinutes(3)]);
    foreach ([$drafted, $mine, $closed] as $pullRequest) {
        PendingReviewComment::factory()->for($pullRequest)->create();
    }

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 3)
        ->where('pullRequests.0.id', $drafted->id)
        ->where('pullRequests.0.attention', 'awaiting')
        ->where('pullRequests.0.has_unsubmitted_review', true)
        ->where('pullRequests.1.attention', 'authored')
        ->where('pullRequests.1.has_unsubmitted_review', false)
        ->where('pullRequests.2.attention', 'approved')
        ->where('pullRequests.2.has_unsubmitted_review', false));
    expect(PullRequest::query()->awaitingMyReview()->pluck('id')->all())->toBe([$drafted->id]);
});

it('keeps pull requests closed in the last two weeks so their AI reviews stay reachable', function () {
    onboardedAccount();
    $closed = PullRequest::factory()->approvedByMe()->closed()->create(['closed_at' => now()->subDays(3)]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 1)
        ->where('pullRequests.0.id', $closed->id)
        ->where('pullRequests.0.state', 'closed'));
});

it('leaves out a pull request a teammate reviewed for one of the user\'s teams', function () {
    onboardedAccount();
    PullRequest::factory()->reviewedByTeammate('acme/reviewers')->create();

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->has('pullRequests', 0));
});

it('lists a pull request a teammate reviewed for one of the user\'s teams when the user keeps them', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::KEEP_ANSWERED_TEAM_REQUESTS, true);
    $reviewedForTeam = PullRequest::factory()->reviewedByTeammate('acme/reviewers')->create();
    PullRequest::factory()->create();
    PullRequest::factory()->create(['answered_team_requests' => null]);

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 1)
        ->where('pullRequests.0.id', $reviewedForTeam->id)
        ->where('pullRequests.0.attention', 'none')
        ->where('pullRequests.0.answered_team_requests', ['acme/reviewers']));
});

it('does not say a teammate reviewed a pull request for the user\'s team while the user does not keep them', function () {
    onboardedAccount();
    $assigned = PullRequest::factory()->reviewedByTeammate('acme/reviewers')->create(['is_assigned_to_me' => true]);

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 1)
        ->where('pullRequests.0.id', $assigned->id)
        ->where('pullRequests.0.answered_team_requests', []));
});

it('counts each pull request\'s open AI findings by severity, leaving out resolved and dismissed ones', function () {
    onboardedAccount();
    $run = ReviewRun::factory()->for(PullRequest::factory()->awaitingMyReview())->create();
    ReviewFinding::factory()->for($run)->create(['severity' => FindingSeverity::Critical]);
    ReviewFinding::factory()->for($run)->count(2)->create(['severity' => FindingSeverity::Low, 'status' => FindingStatus::Read]);
    ReviewFinding::factory()->for($run)->create(['severity' => FindingSeverity::High, 'status' => FindingStatus::NotUseful]);
    ReviewFinding::factory()->for($run)->create(['severity' => FindingSeverity::Medium, 'resolved_at' => now()]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('pullRequests.0.open_findings_count', 3)
        ->where('pullRequests.0.open_findings_by_severity', ['critical' => 1, 'high' => 0, 'medium' => 0, 'low' => 2]));
});

it('sends the latest AI review of each pull request, so the list can show that Claude is reviewing it', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->awaitingMyReview()->create();
    ReviewRun::factory()->for($pullRequest)->create();
    $running = ReviewRun::factory()->running()->for($pullRequest)->create();
    PullRequest::factory()->for(trackedRepository('acme/web'))->awaitingMyReview()->create(['github_updated_at' => now()->subYear()]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('pullRequests.0.latest_review_run.id', $running->id)
        ->where('pullRequests.0.latest_review_run.status', 'running')
        ->where('pullRequests.0.latest_review_run.is_active', true)
        ->where('pullRequests.1.latest_review_run', null));
});

it('says since when a pull request has waited for the user\'s review', function (PullRequestFactory $pullRequest) {
    onboardedAccount();
    $waiting = $pullRequest->create();

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('pullRequests.0.attention', 'awaiting')
        ->where('pullRequests.0.awaiting_review_since', $waiting->review_requested_at->toIso8601String()));
})->with([
    'asked and not answered' => fn () => PullRequest::factory()->awaitingMyReview()->state(['review_requested_at' => now()->subDays(3)]),
    'asked through a team' => fn () => PullRequest::factory()->awaitingTeamReview()->state(['review_requested_at' => now()->subHours(5)]),
    'only commented on since it was asked for' => fn () => PullRequest::factory()->awaitingMyReview()->state([
        'review_requested_at' => now()->subDays(3),
        'my_review_state' => ReviewState::Commented,
        'my_review_submitted_at' => now()->subDay(),
    ]),
    'asked again after the user reviewed it' => fn () => PullRequest::factory()->awaitingMyReview()->approvedByMe()->state([
        'review_requested_at' => now()->subMinutes(10),
    ]),
]);

it('does not say how long a pull request has waited when that is not known, or it is not waiting', function (PullRequestFactory $pullRequest) {
    onboardedAccount();
    $pullRequest->create();

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 1)
        ->where('pullRequests.0.awaiting_review_since', null));
})->with([
    'asked at a time PRism never saw' => fn () => PullRequest::factory()->awaitingMyReview(),
    'reviewed since it was asked for, with that review dismissed' => fn () => PullRequest::factory()->awaitingMyReview()->state([
        'review_requested_at' => now()->subDays(3),
        'my_review_state' => ReviewState::Dismissed,
        'my_review_submitted_at' => now()->subDay(),
    ]),
    'no longer asked, and waiting only on a review the user started' => fn () => PullRequest::factory()->state([
        'is_review_requested_from_me' => true,
        'has_my_pending_review' => true,
        'review_requested_at' => now()->subDays(3),
    ]),
    'closed' => fn () => PullRequest::factory()->awaitingMyReview()->closed()->state(['review_requested_at' => now()->subDays(3)]),
]);

it('does not say there are new commits since the user\'s review on their own pull request', function () {
    onboardedAccount();
    // GitHub keeps a comment review of their own pull request when they reply to a comment on its code.
    PullRequest::factory()->authoredByMe()->create(['my_review_state' => ReviewState::Commented, 'my_review_commit_sha' => 'oldsha', 'head_sha' => 'newsha']);

    $response = $this->get(route('dashboard'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('pullRequests.0.attention', 'authored')
        ->where('pullRequests.0.has_commits_since_my_review', false));
});

it('keeps a merged pull request the user commented on, or that mentions them, listed after it is opened', function (PullRequestFactory $factory) {
    $account = onboardedAccount(['login' => 'octocat', 'mentioned_in' => [], 'commented_in' => []]);
    $merged = $factory->closed()->create();
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => githubPullRequestNode([
        'number' => $merged->number, 'state' => 'MERGED', 'closedAt' => now()->toIso8601ZuluString(), 'mergedAt' => now()->toIso8601ZuluString(),
    ])]]])]);

    // What opening its page does.
    app(RefreshPullRequest::class)->handle($merged, $account);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->has('pullRequests', 1)
        ->where('pullRequests.0.id', $merged->id));
})->with([
    'commented on' => fn () => PullRequest::factory()->commentedOnByMe(),
    'mentions them' => fn () => PullRequest::factory()->mentioningMe(),
    'asked to review' => fn () => PullRequest::factory()->awaitingMyReview()->state(['is_mentioned' => true]),
]);
