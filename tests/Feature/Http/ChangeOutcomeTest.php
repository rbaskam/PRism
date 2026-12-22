<?php

use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Services\AppLock;
use App\Services\AppSettings;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::preventStrayRequests();
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $this->pullRequest = PullRequest::factory()->for(trackedRepository('acme/app'))->create(['number' => 7]);
});

it('answers a comment the page sends on its own with what came of it', function (int $githubStatus, int $status, string $message) {
    Http::fake(['api.github.com/repos/acme/app/issues/7/comments' => Http::response(['message' => 'Locked'], $githubStatus)]);

    $response = $this->postJson(route('pull-requests.comments.store', $this->pullRequest), ['body' => 'Looks good.']);

    $response->assertStatus($status)->assertJsonStructure(['message']);
    expect($response->json('message'))->toContain($message);
    // Nothing is left for the next page to say again.
    $this->get(route('pull-requests.show', $this->pullRequest))
        ->assertInertia(fn (Assert $page) => $page->where('flash', ['success' => null, 'error' => null]));
})->with([
    'accepted' => [201, 200, 'Reply posted.'],
    'refused by GitHub' => [403, 422, 'Locked'],
]);

it('says which field is wrong', function () {
    $this->postJson(route('pull-requests.comments.store', $this->pullRequest), ['body' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');
});

it('has nothing to say about a change that needs no message', function () {
    $comment = PendingReviewComment::factory()->for($this->pullRequest)->create();

    $this->patchJson(route('pending-comments.update', $comment), ['body' => 'Clearer words.'])
        ->assertOk()
        ->assertExactJson(['message' => null]);

    expect($comment->fresh()->body)->toBe('Clearer words.');
});

it('leaves the message of another change for the page it belongs to', function () {
    $this->post(route('pull-requests.review-runs.store', $this->pullRequest));

    $this->postJson(route('pull-requests.pending-comments.store', $this->pullRequest), ['path' => 'app/Foo.php', 'side' => 'RIGHT', 'line' => 3, 'body' => 'Why?'])
        ->assertOk()
        ->assertJson(['message' => 'Added to your review. It’s posted when you submit the review.']);

    $this->get(route('pull-requests.show', $this->pullRequest))
        ->assertInertia(fn (Assert $page) => $page
            ->where('flash.error', 'Connect Claude in Settings → Claude to run AI reviews.')
            ->where('flash.success', null));
});

it('still redirects back with the message for a form that reloads the page', function () {
    $this->from(route('pull-requests.show', $this->pullRequest))
        ->post(route('pull-requests.pending-comments.store', $this->pullRequest), ['path' => 'app/Foo.php', 'side' => 'RIGHT', 'line' => 3, 'body' => 'Why?'])
        ->assertRedirect(route('pull-requests.show', $this->pullRequest))
        ->assertSessionHas('success', 'Added to your review. It’s posted when you submit the review.');
});

it('sends nothing while the app is locked', function () {
    app(AppSettings::class)->set(AppSettings::APP_LOCK_ENABLED, true);
    app(AppLock::class)->setPin('2468');

    $this->postJson(route('pull-requests.comments.store', $this->pullRequest), ['body' => 'Looks good.'])
        ->assertStatus(423)
        ->assertJson(['message' => 'The app is locked.']);
});
