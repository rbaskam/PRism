<?php

use App\Enums\AiTaskStatus;
use App\Enums\CodeChangeStatus;
use App\Enums\FindingStatus;
use App\Enums\ReviewState;
use App\Models\CodeChange;
use App\Models\CodeQuestion;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    onboardedAccount();
});

it('adds up the review requests you got and the reviews you submitted in the last 30 days, oldest first', function () {
    $this->travelTo('2026-11-20 12:00:00');
    PullRequest::factory()->awaitingMyReview()->create(['review_requested_at' => '2026-11-19 09:00:00']);
    PullRequest::factory()->approvedByMe()->create(['review_requested_at' => '2026-11-18 09:00:00', 'my_review_submitted_at' => '2026-11-18 11:00:00']);
    PullRequest::factory()->create(['my_review_state' => ReviewState::ChangesRequested, 'review_requested_at' => '2026-11-10 09:00:00', 'my_review_submitted_at' => '2026-11-10 15:00:00']);
    PullRequest::factory()->create(['my_review_state' => ReviewState::Commented, 'my_review_submitted_at' => '2026-11-19 16:00:00']);
    PullRequest::factory()->create(['my_review_state' => ReviewState::Dismissed, 'my_review_submitted_at' => '2026-11-19 10:00:00']);
    PullRequest::factory()->approvedByMe()->create(['review_requested_at' => '2026-10-01 09:00:00', 'my_review_submitted_at' => '2026-10-02 09:00:00']);

    $response = $this->get(route('stats.index'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('stats/Index')
        ->where('days', 30)
        ->where('periods', [7, 30, 90])
        ->where('since', '2026-10-21T12:00:00+00:00')
        ->where('reviewing.totals', [
            'requests' => 3,
            'reviews' => 3,
            'approved' => 1,
            'changes_requested' => 1,
            'commented' => 1,
            'typical_time_to_review_ms' => 4 * 60 * 60 * 1000,
        ])
        ->where('reviewing.requests', ['2026-11-10T09:00:00+00:00', '2026-11-18T09:00:00+00:00', '2026-11-19T09:00:00+00:00'])
        ->where('reviewing.reviews', [
            ['at' => '2026-11-10T15:00:00+00:00', 'state' => 'CHANGES_REQUESTED'],
            ['at' => '2026-11-18T11:00:00+00:00', 'state' => 'APPROVED'],
            ['at' => '2026-11-19T16:00:00+00:00', 'state' => 'COMMENTED'],
        ]));
});

it('has no typical time to review while none of your reviews followed a request', function () {
    PullRequest::factory()->approvedByMe()->create();
    PullRequest::factory()->approvedByMe()->create(['review_requested_at' => now()->subMinutes(5)]);

    $response = $this->get(route('stats.index'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('reviewing.totals.reviews', 2)
        ->where('reviewing.totals.typical_time_to_review_ms', null));
});

it('adds up what Claude did in the last 30 days, in total and per repository, most expensive first', function () {
    $this->travelTo('2026-11-20 12:00:00');
    $api = trackedRepository('acme/api', ['review_prompt' => 'Look for security problems only.']);
    $web = trackedRepository('acme/web');
    $apiPullRequest = PullRequest::factory()->for($api)->create();
    $webPullRequest = PullRequest::factory()->for($web)->create();
    $apiReview = ReviewRun::factory()->for($apiPullRequest)->create(['cost_usd' => 1.20, 'duration_ms' => 180_000, 'created_at' => '2026-11-18 09:00:00']);
    ReviewRun::factory()->for($apiPullRequest)->create(['cost_usd' => 0.80, 'duration_ms' => 240_000, 'created_at' => '2026-11-19 09:00:00']);
    ReviewRun::factory()->for($webPullRequest)->create(['cost_usd' => 0.50, 'duration_ms' => 60_000, 'created_at' => '2026-11-19 10:00:00']);
    CodeQuestion::factory()->for($webPullRequest)->create(['cost_usd' => 0.10, 'duration_ms' => 30_000, 'created_at' => '2026-11-19 11:00:00']);
    CodeChange::factory()->for($apiPullRequest)->create(['cost_usd' => 2.10, 'duration_ms' => 600_000, 'created_at' => '2026-11-20 08:00:00']);
    ReviewFinding::factory()
        ->count(3)
        ->for($apiReview)
        ->sequence(['status' => FindingStatus::NotUseful], ['status' => FindingStatus::Read], ['status' => FindingStatus::New])
        ->create();
    ReviewRun::factory()->for($apiPullRequest)->create(['cost_usd' => 9.00, 'duration_ms' => 900_000, 'created_at' => '2026-10-01 09:00:00']);

    $response = $this->get(route('stats.index'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('claude.totals', [
            'reviews' => 3,
            'questions' => 1,
            'code_changes' => 1,
            'duration_ms' => 1_110_000,
            'cost_usd' => 4.7,
            'cost_by_kind' => ['review' => 2.5, 'question' => 0.1, 'change' => 2.1],
            'typical_review_duration_ms' => 180_000,
            'findings' => 3,
            'not_useful_findings' => 1,
        ])
        ->where('claude.work', [
            ['at' => '2026-11-18T09:00:00+00:00', 'kind' => 'review', 'cost_usd' => 1.2, 'duration_ms' => 180_000],
            ['at' => '2026-11-19T09:00:00+00:00', 'kind' => 'review', 'cost_usd' => 0.8, 'duration_ms' => 240_000],
            ['at' => '2026-11-19T10:00:00+00:00', 'kind' => 'review', 'cost_usd' => 0.5, 'duration_ms' => 60_000],
            ['at' => '2026-11-19T11:00:00+00:00', 'kind' => 'question', 'cost_usd' => 0.1, 'duration_ms' => 30_000],
            ['at' => '2026-11-20T08:00:00+00:00', 'kind' => 'change', 'cost_usd' => 2.1, 'duration_ms' => 600_000],
        ])
        ->where('claude.repositories', [
            [
                'id' => $api->id,
                'full_name' => 'acme/api',
                'has_custom_review_prompt' => true,
                'reviews' => 2,
                'duration_ms' => 1_020_000,
                'cost_usd' => 4.1,
                'typical_review_duration_ms' => 210_000,
                'findings' => 3,
                'not_useful_findings' => 1,
            ],
            [
                'id' => $web->id,
                'full_name' => 'acme/web',
                'has_custom_review_prompt' => false,
                'reviews' => 1,
                'duration_ms' => 90_000,
                'cost_usd' => 0.6,
                'typical_review_duration_ms' => 60_000,
                'findings' => 0,
                'not_useful_findings' => 0,
            ],
        ]));
});

it('counts only work Claude finished, but all the time and cost it reported', function () {
    ReviewRun::factory()->create(['status' => AiTaskStatus::Failed, 'cost_usd' => 0.30, 'duration_ms' => 20_000]);
    ReviewRun::factory()->running()->create();
    CodeQuestion::factory()->queued()->create();
    CodeChange::factory()->create(['status' => CodeChangeStatus::Failed, 'cost_usd' => 0.25]);
    CodeChange::factory()->create(['status' => CodeChangeStatus::Discarded, 'cost_usd' => 0.50, 'duration_ms' => 40_000]);

    $response = $this->get(route('stats.index'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('claude.totals.reviews', 0)
        ->where('claude.totals.questions', 0)
        ->where('claude.totals.code_changes', 1)
        ->where('claude.totals.duration_ms', 60_000)
        ->where('claude.totals.cost_usd', 1.05)
        ->where('claude.totals.typical_review_duration_ms', null)
        ->has('claude.work', 3));
});

it('shows the period asked for, and 30 days for one it does not offer', function (string $query, int $days, int $reviews) {
    $this->travelTo('2026-11-20 12:00:00');
    ReviewRun::factory()->create(['created_at' => '2026-11-19 09:00:00']);
    ReviewRun::factory()->create(['created_at' => '2026-11-01 09:00:00']);
    ReviewRun::factory()->create(['created_at' => '2026-09-01 09:00:00']);

    $response = $this->get(route('stats.index').$query);

    $response->assertInertia(fn (Assert $page) => $page
        ->where('days', $days)
        ->where('claude.totals.reviews', $reviews));
})->with([
    'the last 7 days' => ['?days=7', 7, 1],
    'the last 90 days' => ['?days=90', 90, 3],
    'a period that is not offered' => ['?days=5', 30, 2],
    'something that is not a number' => ['?days=all', 30, 2],
]);
