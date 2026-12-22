<?php

use App\Enums\ReviewState;
use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use App\Services\DesktopNotifier;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('approves a pull request on GitHub and shows it as approved', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->awaitingTeamReview()->create();
    Http::fake([
        "api.github.com/repos/{$pullRequest->repository->full_name}/pulls/{$pullRequest->number}/reviews" => Http::response(['id' => 1, 'html_url' => 'https://github.com/r/1']),
    ]);

    $response = $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE', 'body' => 'LGTM']);

    $response->assertSessionHas('success', 'Pull request approved.');
    expect($pullRequest->fresh())
        ->my_review_state->toBe(ReviewState::Approved)
        ->is_review_requested_from_me->toBeFalse()
        ->attention()->value->toBe('approved');
    Http::assertSent(fn (Request $request): bool => $request['event'] === 'APPROVE' && $request['body'] === 'LGTM');
});

it('keeps the pull request awaiting your review after a comment when you choose to', function (bool $keepsAwaiting) {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::KEEP_AWAITING_AFTER_COMMENTS, $keepsAwaiting);
    $pullRequest = PullRequest::factory()->awaitingTeamReview()->create();
    Http::fake([
        "api.github.com/repos/{$pullRequest->repository->full_name}/pulls/{$pullRequest->number}/reviews" => Http::response(['id' => 1, 'html_url' => 'https://github.com/r/1']),
    ]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'COMMENT', 'body' => 'What happens when the list is empty?']);

    expect($pullRequest->fresh())
        ->my_review_state->toBe(ReviewState::Commented)
        ->is_review_requested_from_me->toBe($keepsAwaiting);
})->with(['kept awaiting' => true, 'counted as a review' => false]);

it('still says how long a review asked for again has waited after a comment that is kept awaiting', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::KEEP_AWAITING_AFTER_COMMENTS, true);
    $pullRequest = PullRequest::factory()->awaitingMyReview()->create([
        'my_review_state' => ReviewState::Approved,
        'my_review_submitted_at' => now()->subDays(5),
        'my_review_commit_sha' => 'approvedsha',
        'review_requested_at' => now()->subDays(3),
    ]);
    Http::fake([
        "api.github.com/repos/{$pullRequest->repository->full_name}/pulls/{$pullRequest->number}/reviews" => Http::response(['id' => 1, 'html_url' => 'https://github.com/r/1']),
    ]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'COMMENT', 'body' => 'Is the old endpoint still used?']);

    expect($pullRequest->fresh())
        ->my_review_state->toBe(ReviewState::Approved)
        ->my_review_commit_sha->toBe('approvedsha')
        ->awaitingReviewSince()->toEqual($pullRequest->review_requested_at);
});

it('requires a comment when requesting changes', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create();

    $response = $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'REQUEST_CHANGES']);

    $response->assertSessionHasErrors('body');
    Http::assertNothingSent();
});

it('does not let users approve their own pull request', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->authoredByMe()->create();

    $response = $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE']);

    $response->assertSessionHas('error', 'GitHub does not let you approve or request changes on your own pull request.');
    Http::assertNothingSent();
});

it('attaches selected findings as inline review comments', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $finding = ReviewFinding::factory()->create(['path' => 'app/Foo.php', 'line' => 5, 'title' => 'Off by one']);
    $pullRequest = $finding->pullRequest;
    Http::fake([
        "api.github.com/repos/{$pullRequest->repository->full_name}/pulls/{$pullRequest->number}/reviews" => Http::response(['id' => 1, 'html_url' => 'https://github.com/r/1']),
    ]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), [
        'event' => 'REQUEST_CHANGES',
        'body' => 'A couple of things',
        'finding_ids' => [$finding->id],
    ]);

    Http::assertSent(fn (Request $request): bool => $request['event'] === 'REQUEST_CHANGES'
        && $request['comments'][0]['path'] === 'app/Foo.php'
        && $request['comments'][0]['line'] === 5
        && str_contains($request['comments'][0]['body'], 'Off by one'));
    expect($finding->fresh()->posted_at)->not->toBeNull();
});

it('refuses to attach findings while posting findings is turned off', function () {
    onboardedAccount();
    $finding = ReviewFinding::factory()->create();

    $response = $this->post(route('pull-requests.reviews.store', $finding->pull_request_id), [
        'event' => 'COMMENT',
        'finding_ids' => [$finding->id],
    ]);

    $response->assertSessionHas('error', 'Posting findings is turned off in Settings → PR review.');
    Http::assertNothingSent();
});

it('does not post findings that are already on the pull request with a review', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $posted = ReviewFinding::factory()->create(['path' => 'app/Foo.php', 'line' => 5, 'posted_at' => now()->subMinute()]);
    $notPosted = ReviewFinding::factory()->for($posted->pullRequest)->create(['path' => 'app/Bar.php', 'line' => 7]);

    $response = $this->post(route('pull-requests.reviews.store', $posted->pull_request_id), [
        'event' => 'APPROVE',
        'finding_ids' => [$posted->id, $notPosted->id],
    ]);

    $response->assertSessionHas('error', 'Some of the findings you chose are already on the pull request. Reload the page and choose again.');
    expect($notPosted->fresh()->posted_at)->toBeNull()
        ->and($posted->pullRequest->fresh()->my_review_state)->not->toBe(ReviewState::Approved);
    Http::assertNothingSent();
});

it('records the review against the commit you were looking at, not one pushed since', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->awaitingTeamReview()->create(['head_sha' => 'pushedsince']);
    Http::fake(['api.github.com/*' => Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE', 'head_sha' => 'seensha']);

    Http::assertSent(fn (Request $request): bool => $request['commit_id'] === 'seensha');
    expect($pullRequest->fresh())
        ->my_review_commit_sha->toBe('seensha')
        ->hasCommitsSinceMyReview()->toBeTrue();
});

it('records the review against the last synced commit when the page does not say', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->awaitingTeamReview()->create(['head_sha' => 'syncedsha']);
    Http::fake(['api.github.com/*' => Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE']);

    Http::assertSent(fn (Request $request): bool => $request['commit_id'] === 'syncedsha');
});

it('keeps the other comments on their lines when GitHub refuses one that is outside the diff', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $pullRequest = PullRequest::factory()->create([
        'head_sha' => 'seensha',
        'files_head_sha' => 'seensha',
        'files_snapshot' => ['files' => [['path' => 'app/Foo.php', 'patch' => "@@ -4,2 +4,3 @@\n context\n+added\n last"]], 'github_viewed_states' => []],
    ]);
    $inDiff = ReviewFinding::factory()->for($pullRequest)->create(['path' => 'app/Foo.php', 'line' => 5, 'title' => 'On a changed line']);
    $outside = ReviewFinding::factory()->for($pullRequest)->create(['path' => 'app/Foo.php', 'line' => 90, 'title' => 'Far from the change']);
    Http::fake(['api.github.com/*' => Http::sequence()
        ->push(['message' => 'Unprocessable Entity'], 422)
        ->push(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'COMMENT', 'finding_ids' => [$inDiff->id, $outside->id]])
        ->assertSessionHas('success');

    $sent = Http::recorded()->last()[0];
    expect($sent['comments'])->toHaveCount(1)
        ->and($sent['comments'][0]['line'])->toBe(5)
        ->and($sent['body'])->toContain('`app/Foo.php:90`')->toContain('Far from the change')->not->toContain('On a changed line');
});

it('puts every comment in the message when the diff cannot say which line GitHub refused', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $finding = ReviewFinding::factory()->create(['path' => 'app/Foo.php', 'line' => 5, 'title' => 'Off by one']);
    Http::fake(['api.github.com/*' => Http::sequence()
        ->push(['message' => 'Unprocessable Entity'], 422)
        ->push(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $finding->pullRequest), ['event' => 'COMMENT', 'finding_ids' => [$finding->id]]);

    $sent = Http::recorded()->last()[0];
    expect($sent->data())->not->toHaveKey('comments')
        ->and($sent['body'])->toContain('Off by one');
});

it('posts what was written on an earlier commit on that commit, before the review itself', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->create(['number' => 7, 'head_sha' => 'newsha']);
    $earlierReview = ReviewRun::factory()->for($pullRequest)->create(['head_sha' => 'oldsha']);
    $finding = ReviewFinding::factory()->for($pullRequest)->for($earlierReview)->create(['path' => 'app/Foo.php', 'line' => 40, 'title' => 'Off by one']);
    PendingReviewComment::factory()->for($pullRequest)->create(['path' => 'app/Foo.php', 'side' => 'LEFT', 'start_line' => 10, 'line' => 12, 'body' => 'Why remove this?', 'head_sha' => 'oldsha']);
    PendingReviewComment::factory()->for($pullRequest)->create(['path' => 'app/Bar.php', 'line' => 3, 'body' => 'On the latest commit', 'head_sha' => 'newsha']);
    Http::fake(['api.github.com/*' => Http::sequence()
        ->push(['id' => 1, 'html_url' => 'https://example.com/r/1'])
        ->push(['id' => 2, 'html_url' => 'https://example.com/r/2'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE', 'head_sha' => 'newsha', 'finding_ids' => [$finding->id]])
        ->assertSessionHas('success', 'Pull request approved.');

    [$onEarlierCommit, $review] = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->data())->all();
    expect($onEarlierCommit)
        ->toMatchArray(['event' => 'COMMENT', 'commit_id' => 'oldsha'])
        ->not->toHaveKey('body')
        ->and($onEarlierCommit['comments'])->toHaveCount(2)
        ->and($onEarlierCommit['comments'][0])->toBe(['side' => 'LEFT', 'path' => 'app/Foo.php', 'line' => 12, 'body' => 'Why remove this?', 'start_line' => 10, 'start_side' => 'LEFT'])
        ->and($onEarlierCommit['comments'][1])->toMatchArray(['side' => 'RIGHT', 'path' => 'app/Foo.php', 'line' => 40])
        ->and($review)->toBe([
            'event' => 'APPROVE',
            'commit_id' => 'newsha',
            'comments' => [['side' => 'RIGHT', 'path' => 'app/Bar.php', 'line' => 3, 'body' => 'On the latest commit']],
        ]);
    expect($pullRequest->pendingReviewComments()->count())->toBe(0)
        ->and($finding->fresh())->posted_at->not->toBeNull()->github_comment_url->toBe('https://example.com/r/1')
        ->and($pullRequest->fresh()->my_review_commit_sha)->toBe('newsha');
});

it('sends no empty review once every comment is on the commit it was written on', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::factory()->awaitingMyReview()->create(['head_sha' => 'newsha']);
    PendingReviewComment::factory()->for($pullRequest)->create(['head_sha' => 'oldsha']);
    Http::fake(['api.github.com/*' => Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'COMMENT', 'head_sha' => 'newsha'])->assertSessionHas('success');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['commit_id'] === 'oldsha');
    expect($pullRequest->fresh()->my_review_state)->toBe(ReviewState::Commented);
});

it('keeps a comment on its lines after a force push only while they have the same code, and puts it in the message otherwise', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->create(['number' => 7, 'head_sha' => 'newsha']);
    $comment = fn (string $path, string $body, array $attributes = []) => PendingReviewComment::factory()->for($pullRequest)->create(['path' => $path, 'line' => 2, 'body' => $body, 'head_sha' => 'oldsha', ...$attributes]);
    $comment('same.php', 'On the same code', ['start_line' => 1]);
    $comment('elsewhere.php', 'On a line that is in another function now');
    $comment('longer.php', 'On lines of which the first changed', ['start_line' => 1, 'line' => 6]);
    $comment('moved.php', 'On code that moved');
    $comment('gone.php', 'On a file that is gone');
    $comment('same.php', 'On a removed line', ['side' => 'LEFT']);
    $comment('moved.php', 'On a removed line of a changed file', ['side' => 'LEFT']);
    Http::fake([
        'api.github.com/repos/acme/api/contents/same.php*' => Http::response("one\ntwo\n"),
        'api.github.com/repos/acme/api/contents/elsewhere.php?ref=oldsha' => Http::response("function delete() {\n    return true;\n}\n"),
        'api.github.com/repos/acme/api/contents/elsewhere.php?ref=newsha' => Http::response("function create() {\n    return true;\n}\nfunction delete() {\n    return true;\n}\n"),
        'api.github.com/repos/acme/api/contents/longer.php?ref=oldsha' => Http::response("1\n2\n3\n4\n5\n6\n"),
        'api.github.com/repos/acme/api/contents/longer.php?ref=newsha' => Http::response("one\n2\n3\n4\n5\n6\n"),
        'api.github.com/repos/acme/api/contents/moved.php?ref=oldsha' => Http::response("one\ntwo\n"),
        'api.github.com/repos/acme/api/contents/moved.php?ref=newsha' => Http::response("zero\none\ntwo\n"),
        'api.github.com/repos/acme/api/contents/gone.php?ref=oldsha' => Http::response("one\ntwo\n"),
        'api.github.com/repos/acme/api/contents/gone.php?ref=newsha' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/acme/api/pulls/7/reviews' => fn (Request $request) => $request['commit_id'] === 'oldsha'
            ? Http::response(['message' => 'commit_id is not part of the pull request'], 422)
            : Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1']),
    ]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'COMMENT', 'head_sha' => 'newsha'])->assertSessionHas('success');

    $review = Http::recorded()->last()[0];
    expect($review['commit_id'])->toBe('newsha')
        ->and(array_column($review['comments'], 'body'))->toBe(['On the same code', 'On a removed line'])
        ->and($review['body'])->toBe(implode("\n\n---\n\n", [
            "`elsewhere.php:2`\n\nOn a line that is in another function now",
            "`longer.php:1-6`\n\nOn lines of which the first changed",
            "`moved.php:2`\n\nOn code that moved",
            "`gone.php:2`\n\nOn a file that is gone",
            "`moved.php:2`\n\nOn a removed line of a changed file",
        ]))
        ->and($pullRequest->pendingReviewComments()->count())->toBe(0);
});

it('posts the other comments on an earlier commit when GitHub refuses one of them', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::factory()->create(['head_sha' => 'newsha']);
    $earlierReview = ReviewRun::factory()->for($pullRequest)->create(['head_sha' => 'oldsha']);
    $outsideTheDiff = ReviewFinding::factory()->for($pullRequest)->for($earlierReview)->create(['path' => 'app/Foo.php', 'line' => 90, 'title' => 'Far from the change']);
    PendingReviewComment::factory()->for($pullRequest)->create(['path' => 'app/Foo.php', 'line' => 5, 'body' => 'On a changed line', 'head_sha' => 'oldsha']);
    Http::fake([
        'api.github.com/*/contents/*' => Http::sequence()->push('one')->push('two'),
        'api.github.com/*/reviews' => fn (Request $request) => in_array(90, array_column($request['comments'] ?? [], 'line'), true)
            ? Http::response(['message' => 'Unprocessable Entity'], 422)
            : Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1']),
    ]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE', 'head_sha' => 'newsha', 'finding_ids' => [$outsideTheDiff->id]]);

    $accepted = Http::recorded(fn (Request $request, Response $response): bool => $request->method() === 'POST' && $response->successful())
        ->map(fn (array $exchange): array => $exchange[0]->data())->values();
    expect($accepted)->toHaveCount(2)
        ->and($accepted[0])->toMatchArray(['commit_id' => 'oldsha'])
        ->and(array_column($accepted[0]['comments'], 'body'))->toBe(['On a changed line'])
        ->and($accepted[1])->toMatchArray(['commit_id' => 'newsha', 'event' => 'APPROVE'])->not->toHaveKey('comments')
        ->and($accepted[1]['body'])->toContain('`app/Foo.php:90`')->toContain('Far from the change')->not->toContain('On a changed line');
});

it('does not post a comment on an earlier commit again when the review has to be tried twice', function () {
    onboardedAccount();
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::factory()->create(['head_sha' => 'newsha']);
    PendingReviewComment::factory()->for($pullRequest)->create(['body' => 'Written earlier', 'head_sha' => 'oldsha']);
    Http::fake(['api.github.com/*' => Http::sequence()
        ->push(['id' => 1, 'html_url' => 'https://example.com/r/1'])
        ->push(['message' => 'Bad gateway'], 502)
        ->push(['id' => 2, 'html_url' => 'https://example.com/r/2'])]);
    $submit = fn () => $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE', 'head_sha' => 'newsha']);

    $submit()->assertSessionHas('error');
    expect($pullRequest->fresh()->my_review_state)->toBeNull();
    $submit()->assertSessionHas('success');

    $sent = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->data());
    expect($sent->pluck('event')->all())->toBe(['COMMENT', 'APPROVE', 'APPROVE'])
        ->and($sent[2])->not->toHaveKey('comments');
});

it('leaves an earlier approval as it was after a comment, the way GitHub does', function () {
    onboardedAccount();
    $approvedAt = now()->subDays(5)->startOfSecond();
    $pullRequest = PullRequest::factory()->create([
        'head_sha' => 'latestsha',
        'my_review_state' => ReviewState::Approved,
        'my_review_submitted_at' => $approvedAt,
        'my_review_commit_sha' => 'approvedsha',
    ]);
    Http::fake(['api.github.com/*' => Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'COMMENT', 'body' => 'One more thing.']);

    expect($pullRequest->fresh())
        ->my_review_state->toBe(ReviewState::Approved)
        ->my_review_submitted_at->toEqual($approvedAt)
        ->hasCommitsSinceMyReview()->toBeTrue();
});

it('takes the pull request off the Dock badge as soon as the review is submitted', function () {
    onboardedAccount();
    $notifier = $this->spy(DesktopNotifier::class);
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->awaitingMyReview()->create(['has_my_pending_review' => true]);
    Http::fake(['api.github.com/*' => Http::response(['id' => 1, 'html_url' => 'https://example.com/r/1'])]);

    $this->post(route('pull-requests.reviews.store', $pullRequest), ['event' => 'APPROVE']);

    expect($pullRequest->fresh()->hasUnsubmittedReview())->toBeFalse();
    $notifier->shouldHaveReceived('setBadgeCount')->with(0);
});
