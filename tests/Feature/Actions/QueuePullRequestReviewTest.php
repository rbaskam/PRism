<?php

use App\Actions\QueuePullRequestReview;
use App\Enums\AiTaskStatus;
use App\Enums\ClaudeEffort;
use App\Jobs\RunPullRequestReview;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([RunPullRequestReview::class]);
});

it('keeps waiting for a review that is still queued behind others', function () {
    $queued = ReviewRun::factory()->queued()->create(['created_at' => now()->subHours(3)]);

    $run = app(QueuePullRequestReview::class)->handle($queued->pullRequest);

    expect($run->is($queued))->toBeTrue()
        ->and(ReviewRun::count())->toBe(1);
    Queue::assertNothingPushed();
});

it('does not start a second review while Claude is still working on one', function () {
    $running = ReviewRun::factory()->running()->create([
        'ultracode' => true,
        'created_at' => now()->subHours(2),
        // An ultracode review can take an hour.
        'started_at' => now()->subMinutes(59),
        'updated_at' => now()->subSeconds(30),
    ]);

    $run = app(QueuePullRequestReview::class)->handle($running->pullRequest);

    expect($run->is($running))->toBeTrue();
    Queue::assertNothingPushed();
});

it('starts a new review when the last one was left behind', function (array $attributes) {
    $stale = ReviewRun::factory()->create($attributes);

    $run = app(QueuePullRequestReview::class)->handle($stale->pullRequest);

    expect($run->is($stale))->toBeFalse()
        ->and($run->status)->toBe(AiTaskStatus::Queued);
    Queue::assertPushedOn('reviews', RunPullRequestReview::class, fn (RunPullRequestReview $job): bool => $job->reviewRun->is($run));
})->with([
    'running for longer than the queue allows' => [['status' => AiTaskStatus::Running, 'started_at' => now()->subMinutes(76), 'updated_at' => now()]],
    'running but no longer showing it is alive' => [['status' => AiTaskStatus::Running, 'started_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(6)]],
    'queued for over a day' => [['status' => AiTaskStatus::Queued, 'started_at' => null, 'created_at' => now()->subHours(25)]],
]);

it('reviews at the effort from the settings without ultracode, unless the user picked otherwise', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_EFFORT, 'high');
    [$first, $second] = PullRequest::factory()->count(2)->create();

    $run = app(QueuePullRequestReview::class)->handle($first);
    $picked = app(QueuePullRequestReview::class)->handle($second, ClaudeEffort::Max, ultracode: true);

    expect($run->fresh())->effort->toBe(ClaudeEffort::High)->ultracode->toBeFalse()
        ->and($picked->fresh())->effort->toBe(ClaudeEffort::Max)->ultracode->toBeTrue();
    Queue::assertPushed(RunPullRequestReview::class, fn (RunPullRequestReview $job): bool => $job->reviewRun->is($run) && $job->timeout === 1800);
    Queue::assertPushed(RunPullRequestReview::class, fn (RunPullRequestReview $job): bool => $job->reviewRun->is($picked) && $job->timeout === 3600);
});
