<?php

use App\Enums\CodeChangeStatus;
use App\Models\CodeChange;
use App\Models\CodeQuestion;
use App\Models\PullRequest;
use App\Models\ReplyDraft;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use App\Services\ClaudeActivity;

it('lists what the runners are working on, longest running first, and what waits in the order it will start', function () {
    $this->freezeTime();
    app(AppSettings::class)->set(AppSettings::REVIEW_RUNNERS, 3);
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->create(['number' => 42, 'title' => 'Add rate limiting']);
    $review = ReviewRun::factory()->running()->for($pullRequest)->create(['started_at' => now()->subMinutes(4)]);
    $change = CodeChange::factory()->running()->for($pullRequest)->create(['started_at' => now()->subMinutes(9)]);
    $question = CodeQuestion::factory()->queued()->for($pullRequest)->create(['created_at' => now()->subMinutes(2)]);
    $draft = ReplyDraft::factory()->queued()->for($pullRequest)->create(['created_at' => now()->subMinutes(3)]);

    $activity = app(ClaudeActivity::class)->summary();

    expect($activity['runners'])->toBe(3)
        ->and($activity['running'])->toBe([
            [
                'id' => "change-{$change->id}",
                'kind' => 'change',
                'pull_request_id' => $pullRequest->id,
                'reference' => 'acme/api#42',
                'title' => 'Add rate limiting',
                'status' => 'running',
                'since' => now()->subMinutes(9)->toIso8601String(),
            ],
            [
                'id' => "review-{$review->id}",
                'kind' => 'review',
                'pull_request_id' => $pullRequest->id,
                'reference' => 'acme/api#42',
                'title' => 'Add rate limiting',
                'status' => 'running',
                'since' => now()->subMinutes(4)->toIso8601String(),
            ],
        ])
        ->and(array_column($activity['queued'], 'id'))->toBe(["reply-{$draft->id}", "question-{$question->id}"])
        ->and(array_column($activity['queued'], 'status'))->toBe(['queued', 'queued']);
});

it('counts a reply draft as running from when Claude picked it up', function () {
    $this->freezeTime();
    $draft = ReplyDraft::factory()->running()->create(['created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinute()]);

    $activity = app(ClaudeActivity::class)->summary();

    expect($activity['running'])->toHaveCount(1)
        ->and($activity['running'][0]['id'])->toBe("reply-{$draft->id}")
        ->and($activity['running'][0]['since'])->toBe(now()->subMinute()->toIso8601String());
});

it('leaves out work that finished, waits on the user, was interrupted when PRism quit or was lost while waiting', function () {
    ReviewRun::factory()->create();
    CodeQuestion::factory()->create();
    ReplyDraft::factory()->create();
    CodeChange::factory()->create();
    CodeChange::factory()->create(['status' => CodeChangeStatus::Pushing]);
    CodeQuestion::factory()->running()->create(['started_at' => now()->subMinutes(31)]);
    CodeChange::factory()->running()->create(['started_at' => now()->subMinutes(31)]);
    ReplyDraft::factory()->running()->create(['updated_at' => now()->subMinutes(31)]);
    CodeQuestion::factory()->queued()->create(['created_at' => now()->subHours(25)]);

    $activity = app(ClaudeActivity::class)->summary();

    expect($activity)->toBe(['runners' => 2, 'running' => [], 'queued' => []]);
});
