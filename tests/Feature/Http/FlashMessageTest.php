<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\PullRequest;
use App\Services\AppSettings;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

it('keeps a flash message for the page when a background poll arrives first', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create();
    $this->post(route('pull-requests.review-runs.store', $pullRequest));
    $this->get(route('pull-requests.show', $pullRequest), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'pull-requests/Show',
        'X-Inertia-Partial-Data' => 'counts',
    ]);

    $response = $this->get(route('pull-requests.show', $pullRequest));

    $response->assertInertia(fn (Assert $page) => $page->where('flash.error', 'Connect Claude in Settings → Claude to run AI reviews.'));
});

it('keeps what went wrong for the page when one of its own JSON requests arrives first', function (Closure $request) {
    Queue::fake();
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::factory()->create();
    $this->post(route('pull-requests.review-runs.store', $pullRequest));
    $request->call($this, $pullRequest)->assertSuccessful();

    $this->get(route('pull-requests.show', $pullRequest))
        ->assertInertia(fn (Assert $page) => $page->where('flash.error', 'Connect Claude in Settings → Claude to run AI reviews.'));

    $this->from(route('pull-requests.show', $pullRequest))->post(route('pull-requests.comments.store', $pullRequest), ['body' => '']);
    $request->call($this, $pullRequest)->assertSuccessful();

    $this->get(route('pull-requests.show', $pullRequest))
        ->assertInertia(fn (Assert $page) => $page->where('flash.error', null)->has('errors.body'));
})->with([
    'the user is still there' => [fn () => $this->postJson(route('activity.store'))],
    'the bell opens' => [fn () => $this->getJson(route('alerts.index'))],
    'the window gets the focus' => [fn () => $this->postJson(route('sync.on-return'))],
]);
