<?php

use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\ClaudeUsage;

it('takes the typical review time from the middle of the repository\'s own latest reviews', function () {
    $repository = trackedRepository('acme/api');
    ReviewRun::factory()
        ->count(3)
        ->for(PullRequest::factory()->for($repository))
        ->sequence(['duration_ms' => 60_000], ['duration_ms' => 600_000], ['duration_ms' => 120_000])
        ->create();
    ReviewRun::factory()->create(['duration_ms' => 900_000]);

    $typical = app(ClaudeUsage::class)->typicalReviewDuration($repository);

    expect($typical)->toBe(['duration_ms' => 120_000, 'scope' => 'repository']);
});

it('falls back to every repository\'s reviews while the repository has had fewer than three', function () {
    $repository = trackedRepository('acme/api');
    ReviewRun::factory()->for(PullRequest::factory()->for($repository))->create(['duration_ms' => 60_000]);
    ReviewRun::factory()->count(2)->sequence(['duration_ms' => 200_000], ['duration_ms' => 400_000])->create();

    $typical = app(ClaudeUsage::class)->typicalReviewDuration($repository);

    expect($typical)->toBe(['duration_ms' => 200_000, 'scope' => 'all']);
});

it('has no typical review time until three reviews have completed and recorded how long they took', function () {
    $repository = trackedRepository('acme/api');
    ReviewRun::factory()->count(2)->create(['duration_ms' => 60_000]);
    ReviewRun::factory()->running()->create(['duration_ms' => 60_000]);
    ReviewRun::factory()->create(['duration_ms' => null]);

    $typical = app(ClaudeUsage::class)->typicalReviewDuration($repository);

    expect($typical)->toBeNull();
});
