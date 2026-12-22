<?php

use App\Jobs\SyncRepository;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\Repository;
use Illuminate\Support\Facades\Queue;

it('tracks the chosen repositories, stops tracking the rest and syncs the new ones', function () {
    Queue::fake([SyncRepository::class]);
    GithubAccount::factory()->create(['untracked_review_requests' => ['acme/api', 'acme/web']]);
    $dropped = Repository::factory()->create();

    $response = $this->put(route('tracked-repositories.update'), [
        'repositories' => [[
            'github_id' => 555,
            'owner' => 'acme',
            'name' => 'api',
            'full_name' => 'acme/api',
            'html_url' => 'https://github.com/acme/api',
            'default_branch' => 'main',
            'is_private' => true,
        ]],
        'redirect_to' => 'onboarding.claude',
    ]);

    $response->assertRedirect(route('onboarding.claude'));
    expect(Repository::where('github_id', 555)->sole()->is_tracked)->toBeTrue()
        ->and($dropped->fresh()->is_tracked)->toBeFalse()
        ->and(GithubAccount::sole()->untracked_review_requests)->toBe(['acme/web']);
    Queue::assertPushed(SyncRepository::class, fn (SyncRepository $job): bool => $job->repository->github_id === 555);
});

it('stops counting reviews in a repository that is no longer tracked', function () {
    onboardedAccount();
    $repository = trackedRepository('acme/api');
    PullRequest::factory()->for($repository)->awaitingMyReview()->create();
    $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('counts.awaiting_review', 1));

    $this->put(route('tracked-repositories.update'), ['repositories' => []]);

    $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('counts.awaiting_review', 0));
});

it('syncs a repository tracked again like a new one, so what happened in between is not news', function () {
    Queue::fake([SyncRepository::class]);
    onboardedAccount();
    $repository = Repository::factory()->untracked()->create(['synced_at' => now()->subWeeks(3)]);

    $this->put(route('tracked-repositories.update'), ['repositories' => [$repository->only(['github_id', 'owner', 'name', 'full_name', 'html_url'])]]);

    expect($repository->fresh())
        ->is_tracked->toBeTrue()
        ->synced_at->toBeNull();
    Queue::assertPushed(SyncRepository::class);
});
