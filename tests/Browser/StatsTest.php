<?php

use App\Enums\FindingStatus;
use App\Enums\ReviewState;
use App\Models\CodeQuestion;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;

/**
 * JavaScript that reads a section's headline numbers as "label: value", in the order they are shown.
 */
function statTiles(string $section): string
{
    return "[...document.querySelectorAll('[data-stats-section=\"{$section}\"] [data-stat]')]"
        .".map((tile) => tile.querySelector('dt').textContent.trim() + ': ' + tile.querySelector('dd').textContent.trim())";
}

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
});

it('adds up your reviewing and what Claude did, with the numbers behind a chart as a table', function () {
    $api = trackedRepository('acme/api', ['review_prompt' => 'Look for security problems only.']);
    PullRequest::factory()->for($api)->approvedByMe()->create(['review_requested_at' => now()->subHours(30), 'my_review_submitted_at' => now()->subHours(28)]);
    PullRequest::factory()->for($api)->create([
        'my_review_state' => ReviewState::ChangesRequested,
        'review_requested_at' => now()->subHours(8),
        'my_review_submitted_at' => now()->subHours(4),
    ]);
    PullRequest::factory()->for($api)->awaitingMyReview()->create(['review_requested_at' => now()->subHours(3)]);
    $pullRequest = PullRequest::factory()->for($api)->create();
    $review = ReviewRun::factory()->for($pullRequest)->create(['cost_usd' => 1.25, 'duration_ms' => 240_000, 'created_at' => now()->subHours(5)]);
    ReviewRun::factory()->for($pullRequest)->create(['cost_usd' => 0.75, 'duration_ms' => 120_000, 'created_at' => now()->subHours(4)]);
    CodeQuestion::factory()->for($pullRequest)->create(['cost_usd' => 0.10, 'duration_ms' => 60_000, 'created_at' => now()->subHours(3)]);
    ReviewFinding::factory()->for($review)->count(4)->sequence(
        ['status' => FindingStatus::NotUseful],
        ['status' => FindingStatus::New],
        ['status' => FindingStatus::New],
        ['status' => FindingStatus::New],
    )->create();

    $page = visit('/stats')
        ->assertSee('Your reviewing and what Claude did for you over the last 30 days.')
        ->assertScript(statTiles('reviewing'), ['Asked to review: 3', 'Reviews submitted: 2', 'Approved: 1', 'Typical time to review: 3h'])
        ->assertScript(statTiles('claude'), ['Reviews run: 2', 'Time working: 7m', 'Typical review: 3m', 'Cost: $2.10', 'Findings marked not useful: 25%'])
        ->assertSee('1 of 4 findings')
        ->assertCount('[data-chart]', 4)
        ->assertCount('[data-stats-section="reviewing"] [data-chart]:first-of-type [data-chart-column]', 31)
        ->assertSeeIn('[data-stats-repositories]', 'acme/api')
        ->assertSeeIn('[data-stats-repositories]', 'Own prompt')
        ->assertSeeIn('[data-stats-repositories]', '1 of 4');

    $page->keys('[data-stats-section="reviewing"] [data-chart]:first-of-type [role="group"]', 'End')
        ->assertScript('/: \\d+$/.test(document.querySelector("[data-stats-section=reviewing] [data-chart-readout]").textContent.trim())', true);

    clickOnce($page, 'internal:role=button[name="Show Cost per day as a table"s]')
        ->assertVisible('internal:role=button[name="Show Cost per day as a chart"s]')
        ->assertScript(
            '(() => { const rows = [...document.querySelectorAll("[data-stats-section=claude] [data-chart] tbody tr")];'
            .' return [rows.length, rows.reduce((sum, row) => sum + Number(row.children[1].textContent.trim().replace("$", "")), 0)]; })()',
            [31, 2],
        )
        ->assertNoJavaScriptErrors();
});

it('shows the period you pick', function () {
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->create();
    ReviewRun::factory()->for($pullRequest)->create(['cost_usd' => 0.50, 'duration_ms' => 120_000, 'created_at' => now()->subHours(2)]);
    ReviewRun::factory()->for($pullRequest)->create(['cost_usd' => 0.50, 'duration_ms' => 120_000, 'created_at' => now()->subDays(20)]);
    ReviewRun::factory()->for($pullRequest)->create(['cost_usd' => 0.50, 'duration_ms' => 120_000, 'created_at' => now()->subDays(60)]);

    $page = visit('/stats')
        ->assertScript(statTiles('claude').'[0]', 'Reviews run: 2')
        ->assertAttribute('nav[aria-label="Period"] a[aria-current]', 'href', url('/stats?days=30'));

    clickOnce($page, 'Last 7 days')
        ->waitForText('over the last 7 days')
        ->assertQueryStringHas('days', '7')
        ->assertScript(statTiles('claude').'[0]', 'Reviews run: 1')
        ->assertSee('Cost per day');

    clickOnce($page, 'Last 90 days')
        ->waitForText('over the last 90 days')
        ->assertScript(statTiles('claude').'[0]', 'Reviews run: 3')
        ->assertSee('Cost per week')
        ->assertCount('[data-stats-section="claude"] [data-chart]:first-of-type [data-chart-column]', 13)
        ->assertNoJavaScriptErrors();
});

it('says so when there is nothing to count yet', function () {
    visit('/stats')
        ->assertSee('No review requests or reviews in the last 30 days')
        ->assertSee('Claude did nothing in the last 30 days')
        ->assertMissing('[data-chart]')
        ->assertNoJavaScriptErrors();
});

it('lines up charts that sit next to each other when only one has a legend', function () {
    PullRequest::factory()->for(trackedRepository('acme/api'))->approvedByMe()->create([
        'review_requested_at' => now()->subHours(30),
        'my_review_submitted_at' => now()->subHours(28),
    ]);

    visit('/stats')
        ->resize(1512, 949)
        ->assertScript(<<<'JS'
            () => {
                const plots = [...document.querySelectorAll('[data-stats-section="reviewing"] [data-chart] [role="group"]')];
                const [first, second] = plots.map((plot) => plot.getBoundingClientRect());

                return plots.length === 2 && first.left < second.left && Math.abs(first.bottom - second.bottom) <= 1;
            }
            JS, true)
        ->assertNoJavaScriptErrors();
});
