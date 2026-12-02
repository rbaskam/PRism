<?php

use App\Models\CodeQuestion;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use Inertia\Testing\AssertableInertia as Assert;

it('shares what Claude is working on and what is waiting, so the sidebar and every page can show it', function () {
    $this->freezeTime();
    onboardedAccount();
    $running = PullRequest::factory()->create(['number' => 42, 'title' => 'Add rate limiting']);
    $waiting = PullRequest::factory()->create(['number' => 43, 'title' => 'Cache the dashboard']);
    $review = ReviewRun::factory()->running()->for($running)->create();
    $queuedReview = ReviewRun::factory()->queued()->for($waiting)->create(['created_at' => now()->subHours(2)]);
    $question = CodeQuestion::factory()->queued()->for($waiting)->create(['created_at' => now()->subMinute()]);
    ReviewRun::factory()->create();
    ReviewRun::factory()->running()->create(['started_at' => now()->subHours(2)]);

    $response = $this->get(route('dashboard'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('claudeActivity.runners', 2)
        ->where('claudeActivity.running', [
            [
                'id' => "review-{$review->id}",
                'kind' => 'review',
                'pull_request_id' => $running->id,
                'reference' => $running->repository->full_name.'#42',
                'title' => 'Add rate limiting',
                'status' => 'running',
                'since' => now()->toIso8601String(),
            ],
        ])
        ->where('claudeActivity.queued', [
            [
                'id' => "review-{$queuedReview->id}",
                'kind' => 'review',
                'pull_request_id' => $waiting->id,
                'reference' => $waiting->repository->full_name.'#43',
                'title' => 'Cache the dashboard',
                'status' => 'queued',
                'since' => now()->subHours(2)->toIso8601String(),
            ],
            [
                'id' => "question-{$question->id}",
                'kind' => 'question',
                'pull_request_id' => $waiting->id,
                'reference' => $waiting->repository->full_name.'#43',
                'title' => 'Cache the dashboard',
                'status' => 'queued',
                'since' => now()->subMinute()->toIso8601String(),
            ],
        ]));
});
