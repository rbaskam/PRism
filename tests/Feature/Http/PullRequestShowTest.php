<?php

use App\Actions\RefreshPullRequest;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the open findings most severe first, then the dismissed ones, then the resolved, and counts only the open', function () {
    onboardedAccount();
    $run = ReviewRun::factory()->create();
    $low = ReviewFinding::factory()->for($run)->create(['pull_request_id' => $run->pull_request_id, 'severity' => 'low']);
    $resolvedCritical = ReviewFinding::factory()->for($run)->create(['pull_request_id' => $run->pull_request_id, 'severity' => 'critical', 'resolved_at' => now()]);
    $notBlockerCritical = ReviewFinding::factory()->for($run)->create(['pull_request_id' => $run->pull_request_id, 'severity' => 'critical', 'status' => 'not_blocker']);
    $notUsefulHigh = ReviewFinding::factory()->for($run)->create(['pull_request_id' => $run->pull_request_id, 'severity' => 'high', 'status' => 'not_useful']);
    $readHigh = ReviewFinding::factory()->for($run)->create(['pull_request_id' => $run->pull_request_id, 'severity' => 'high', 'status' => 'read']);
    $pullRequest = $run->pullRequest;

    $response = $this->get(route('pull-requests.show', $pullRequest));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('pull-requests/Show')
        ->where('findings.0.id', $readHigh->id)
        ->where('findings.1.id', $low->id)
        ->where('findings.2.id', $notBlockerCritical->id)
        ->where('findings.3.id', $notUsefulHigh->id)
        ->where('findings.4.id', $resolvedCritical->id)
        ->where('pullRequest.open_findings_count', 2)
        ->where('permissions.can_post_findings', false)
        ->missing('conversation'));
});

it('loads the review threads and comments from GitHub when the conversation is requested', function () {
    Http::preventStrayRequests();
    onboardedAccount(['login' => 'octocat']);
    $pullRequest = PullRequest::factory()->create(['number' => 1]);
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => githubPullRequestNode([
        'number' => 1,
        'title' => 'Renamed on GitHub',
        'bodyHTML' => '<p>Description</p>',
        'reviewThreads' => ['nodes' => [[
            'id' => 'PRRT_1',
            'isResolved' => false,
            'isOutdated' => false,
            'path' => 'app/Foo.php',
            'diffSide' => 'LEFT',
            'line' => 12,
            'originalLine' => 12,
            'comments' => ['nodes' => [[
                'id' => 'PRRC_1', 'databaseId' => 321, 'body' => 'Why?', 'bodyHTML' => '<p>Why?</p>',
                'createdAt' => '2026-10-02T10:00:00Z', 'url' => 'https://github.com/x', 'diffHunk' => '@@ -1 +1 @@',
                'author' => ['login' => 'reviewer', 'avatarUrl' => null],
            ]]],
        ]]],
        'conversation' => ['nodes' => []],
        'reviews' => ['nodes' => []],
    ])]]])]);

    $response = $this->get(route('pull-requests.show', $pullRequest));

    $response->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('conversation.threads.0.id', 'PRRT_1')
            ->where('conversation.threads.0.side', 'LEFT')
            ->where('conversation.threads.0.diff_hunk', '@@ -1 +1 @@')
            ->where('conversation.threads.0.comments.0.database_id', 321)));
    expect($pullRequest->fresh())
        ->title->toBe('Renamed on GitHub')
        ->body_html->toBe('<p>Description</p>');
});

it('shows the saved conversation without asking GitHub while nothing has changed', function () {
    Http::preventStrayRequests();
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create([
        'github_updated_at' => now()->subHour(),
        'conversation' => ['threads' => [], 'comments' => [['node_id' => 'IC_1', 'body' => 'Saved']], 'reviews' => []],
        'conversation_synced_at' => now()->subMinutes(10),
    ]);

    $response = $this->get(route('pull-requests.show', $pullRequest));

    $response->assertInertia(fn (Assert $page) => $page->where('conversation.comments.0.body', 'Saved'));
    Http::assertNothingSent();
});

it('loads the conversation from GitHub again once the pull request has changed', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create([
        'github_updated_at' => now(),
        'conversation' => ['threads' => [], 'comments' => [], 'reviews' => []],
        'conversation_synced_at' => now()->subHour(),
    ]);

    $response = $this->get(route('pull-requests.show', $pullRequest));

    $response->assertInertia(fn (Assert $page) => $page->missing('conversation'));
});

it('says the conversation could not be loaded when GitHub answers with a GraphQL error', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create();
    Http::fake([
        'api.github.com/graphql' => Http::response(['data' => null, 'errors' => [['message' => 'Something went wrong while executing your query.']]]),
        'api.github.com/*' => Http::response([]),
    ]);

    $this->get(route('pull-requests.show', $pullRequest))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('conversation.error', fn (?string $error): bool => str_contains((string) $error, 'Something went wrong'))
            ->etc()));
});

it('notices a comment added while the conversation was being loaded, and leaves out a review still being written', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['title' => 'Add dark mode']);
    $review = ['id' => 'PRR_1', 'databaseId' => 1, 'body' => 'Half a thought', 'bodyHTML' => '<p>Half a thought</p>', 'submittedAt' => null, 'url' => null, 'author' => ['login' => 'octocat', 'avatarUrl' => null]];
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => githubPullRequestNode([
        'number' => $pullRequest->number,
        'updatedAt' => now()->subMinute()->toIso8601ZuluString(),
        'reviewThreads' => ['nodes' => []],
        'conversation' => ['nodes' => []],
        'reviews' => ['nodes' => [[...$review, 'state' => 'PENDING'], [...$review, 'id' => 'PRR_2', 'state' => 'APPROVED']]],
    ])]]])]);

    $conversation = app(RefreshPullRequest::class)->handle($pullRequest, GithubAccount::current());

    expect(array_column($conversation['reviews'], 'node_id'))->toBe(['PRR_2'])
        ->and($pullRequest->hasCurrentConversation())->toBeTrue();

    $pullRequest->update(['github_updated_at' => now()->subSeconds(30)]);

    expect($pullRequest->hasCurrentConversation())->toBeFalse();
});
