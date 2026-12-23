<?php

use App\Enums\AiTaskStatus;
use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Jobs\RunPullRequestReview;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use Illuminate\Support\Facades\Queue;

it('queues an AI review with the rendered review prompt', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::REVIEW_PROMPT, 'Review {repository}#{number} please');
    $pullRequest = PullRequest::factory()->create(['number' => 1578]);

    $response = $this->post(route('pull-requests.review-runs.store', $pullRequest));

    $response->assertRedirect()->assertSessionHas('success');
    $run = ReviewRun::sole();
    expect($run)
        ->status->toBe(AiTaskStatus::Queued)
        ->prompt->toBe("Review {$pullRequest->repository->full_name}#1578 please")
        ->head_sha->toBe($pullRequest->head_sha);
    Queue::assertPushedOn('reviews', RunPullRequestReview::class, fn (RunPullRequestReview $job): bool => $job->reviewRun->is($run));
});

it('starts reviews with the effort and ultracode the user picked', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    [$first, $second, $third] = PullRequest::factory()->count(3)->create();

    $this->post(route('pull-requests.review-runs.store', $first), ['effort' => 'xhigh', 'ultracode' => true])->assertSessionHasNoErrors();
    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$second->id, $third->id], 'effort' => 'low', 'ultracode' => true])
        ->assertSessionHasNoErrors();

    expect(ReviewRun::query()->orderBy('id')->get()->map(fn (ReviewRun $run): array => [$run->pull_request_id, $run->effort, $run->ultracode])->all())->toBe([
        [$first->id, ClaudeEffort::ExtraHigh, true],
        [$second->id, ClaudeEffort::Low, true],
        [$third->id, ClaudeEffort::Low, true],
    ]);
});

it('refuses to start reviews with an effort Claude Code does not have', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::factory()->create();

    $this->post(route('pull-requests.review-runs.store', $pullRequest), ['effort' => 'extreme'])->assertSessionHasErrors('effort');
    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$pullRequest->id], 'effort' => 'extreme'])->assertSessionHasErrors('effort');

    expect(ReviewRun::count())->toBe(0);
});

it('does not start a second review while one is running', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $running = ReviewRun::factory()->queued()->create();

    $this->post(route('pull-requests.review-runs.store', $running->pull_request_id));

    expect(ReviewRun::count())->toBe(1);
    Queue::assertNothingPushed();
});

it('asks the user to connect Claude before running a review', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create();

    $response = $this->post(route('pull-requests.review-runs.store', $pullRequest));

    $response->assertSessionHas('error', 'Connect Claude in Settings → Claude to run AI reviews.');
    expect(ReviewRun::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('cancels a review that has not finished', function () {
    onboardedAccount();
    $run = ReviewRun::factory()->running()->create();

    $response = $this->from(route('pull-requests.show', $run->pull_request_id))->post(route('review-runs.cancel', $run));

    $response->assertRedirect(route('pull-requests.show', $run->pull_request_id))->assertSessionHas('success', 'AI review cancelled.');
    expect($run->fresh())
        ->status->toBe(AiTaskStatus::Cancelled)
        ->finished_at->not->toBeNull();
});

it('leaves a review that already finished as it was', function () {
    onboardedAccount();
    $run = ReviewRun::factory()->create();

    $this->post(route('review-runs.cancel', $run))->assertRedirect()->assertSessionMissing('success');

    expect($run->fresh()->status)->toBe(AiTaskStatus::Completed);
});

it('starts a new review once the last one was cancelled', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $cancelled = ReviewRun::factory()->running()->create(['status' => AiTaskStatus::Cancelled]);

    $this->post(route('pull-requests.review-runs.store', $cancelled->pull_request_id));

    expect(ReviewRun::count())->toBe(2);
    Queue::assertPushed(RunPullRequestReview::class);
});

it('queues AI reviews of several pull requests at once, in the order they were chosen', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    [$first, $second, $third] = PullRequest::factory()->count(3)->create();

    $response = $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$third->id, $first->id, $second->id]]);

    $response->assertRedirect()->assertSessionHas(
        'success',
        'AI reviews started for 3 pull requests. Claude reviews them in the background.',
    );
    expect(ReviewRun::query()->orderBy('id')->pluck('pull_request_id')->all())->toBe([$third->id, $first->id, $second->id])
        ->and(ReviewRun::query()->pluck('status')->unique()->all())->toBe([AiTaskStatus::Queued]);
    Queue::assertPushedOn('reviews', RunPullRequestReview::class);
    Queue::assertPushed(RunPullRequestReview::class, 3);
});

it('leaves the pull requests that already have an AI review running out of a bulk review, and says so', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $running = ReviewRun::factory()->running()->create();
    $pullRequest = PullRequest::factory()->create();

    $response = $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$running->pull_request_id, $pullRequest->id]]);

    $response->assertSessionHas('success', 'AI review started for 1 pull request. 1 already had one running.');
    expect(ReviewRun::count())->toBe(2)
        ->and($pullRequest->reviewRuns()->count())->toBe(1);
    Queue::assertPushed(RunPullRequestReview::class, 1);
});

it('says so when every pull request in a bulk review already has an AI review running', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $runs = ReviewRun::factory()->queued()->count(2)->create();

    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => $runs->pluck('pull_request_id')->all()])
        ->assertSessionHas('success', 'Those pull requests already have AI reviews running.');

    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$runs->first()->pull_request_id]])
        ->assertSessionHas('success', 'That pull request already has an AI review running.');

    expect(ReviewRun::count())->toBe(2);
    Queue::assertNothingPushed();
});

it('skips pull requests that are gone by the time a bulk review starts', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::factory()->create();

    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$pullRequest->id, 999999]])
        ->assertSessionHas('success', 'AI review started for 1 pull request.');

    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [999999]])
        ->assertSessionHas('error', 'Those pull requests are no longer listed. Sync with GitHub and try again.');

    expect(ReviewRun::count())->toBe(1);
});

it('asks the user to connect Claude before running a bulk review', function () {
    Queue::fake([RunPullRequestReview::class]);
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create();

    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => [$pullRequest->id]])
        ->assertSessionHas('error', 'Connect Claude in Settings → Claude to run AI reviews.');

    expect(ReviewRun::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('needs at least one pull request for a bulk review', function (mixed $pullRequestIds) {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);

    $this->post(route('review-runs.bulk-store'), ['pull_request_ids' => $pullRequestIds])
        ->assertSessionHasErrors('pull_request_ids');

    expect(ReviewRun::count())->toBe(0);
})->with([
    'none' => [[]],
    'not a list' => ['all'],
]);
