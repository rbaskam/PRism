<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\PullRequest;
use App\Services\AppSettings;
use Tests\Browser\Support\FakeGithub;

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
    trackedRepository('acme/api');
    $this->github = (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', [
                ...FakeGithub::requestedFrom('octocat'),
                'conversation' => ['nodes' => [FakeGithub::comment('hubot', 'Should the limit be configurable?')]],
            ]),
        ])
        ->fake();
    syncFromGithub();
});

it('lists alerts under the bell and opens one where it happened', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $alert = Alert::factory()->create([
        'type' => AlertType::MyPullRequests,
        'title' => 'New activity on your pull request',
        'body' => 'acme/api: Add rate limiting',
        'url' => "/pull-requests/{$pullRequest->id}?tab=conversation",
    ]);

    $page = visit('/')->assertPresent('button[aria-label="Notifications, 1 unread"]');
    clickOnce($page, 'button[aria-label="Notifications, 1 unread"]')
        ->waitForText('New activity on your pull request')
        ->assertSee('acme/api: Add rate limiting');
    clickOnce($page, '[role="dialog"] li:has-text("New activity on your pull request") button')
        ->waitForText('Should the limit be configurable?')
        ->assertPathIs("/pull-requests/{$pullRequest->id}")
        ->assertPresent('[role="tab"][data-state="active"]:has-text("Conversation")')
        ->assertPresent('button[aria-label="Notifications"]')
        ->assertNoJavaScriptErrors();

    expect($alert->fresh()->read_at)->not->toBeNull();
});

it('opens the page of a desktop notification you click, and keeps what you were writing', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $this->github->withPullRequests('acme/api', [FakeGithub::pullRequest(102, 'Fix login redirect')]);
    syncFromGithub();
    [$first, $second] = [PullRequest::firstWhere('number', 101), PullRequest::firstWhere('number', 102)];
    $comment = 'textarea[placeholder="Add a comment to the pull request…"]';

    $page = visitInDesktopApp("/pull-requests/{$first->id}?tab=conversation")
        ->waitForText('Should the limit be configurable?')
        ->fill($comment, 'Yes, because');
    clickNotification($page, "/pull-requests/{$second->id}")
        ->waitForText('Fix login redirect')
        ->assertPathIs("/pull-requests/{$second->id}")
        ->back()
        ->waitForText('Should the limit be configurable?')
        ->assertValue($comment, 'Yes, because')
        ->assertNoJavaScriptErrors();
});

it('slides the list of alerts in from the edge of the window', function () {
    Alert::factory()->create(['title' => 'New activity on your pull request']);

    clickOnce(visit('/'), 'button[aria-label="Notifications, 1 unread"]')
        ->waitForText('New activity on your pull request')
        ->assertScript(<<<'JS'
            function () {
                const panel = document.querySelector('[role="dialog"]');

                // Play the opening animation again and stop it on its first frame.
                panel.style.animationName = 'none';
                panel.getBoundingClientRect();
                panel.style.animationName = '';
                const opening = panel.getAnimations().find((animation) => animation.animationName === 'enter');
                opening.pause();
                opening.currentTime = 0;

                const left = Math.round(panel.getBoundingClientRect().left);
                opening.finish();

                return left >= window.innerWidth ? 'starts outside the window' : `starts ${window.innerWidth - left}px inside the window`;
            }
            JS, 'starts outside the window')
        ->assertNoJavaScriptErrors();
});

it('marks every alert as read', function () {
    Alert::factory()->count(2)->create();

    $page = visit('/');
    trackRequests($page);
    clickOnce($page, 'button[aria-label="Notifications, 2 unread"]');
    clickOnce($page, 'internal:role=button[name="Mark all as read"i]');
    waitForRequests($page);

    $page->navigate('/')
        ->assertPresent('button[aria-label="Notifications"]')
        ->assertNoJavaScriptErrors();

    expect(Alert::query()->unread()->count())->toBe(0);
});

it('shows a new pull request found by a sync under the bell', function () {
    app(AppSettings::class)->set('notifications.'.AlertType::NewPullRequests->value, true);
    $this->github->withPullRequests('acme/api', [FakeGithub::pullRequest(102, 'Fix login redirect')]);
    syncFromGithub();

    clickOnce(visit('/'), 'button[aria-label="Notifications, 1 unread"]')
        ->waitForText('New pull request')
        ->assertSee('acme/api#102: Fix login redirect')
        ->assertNoJavaScriptErrors();
});

it('brings the unread alerts back when marking them as read fails', function () {
    Alert::factory()->count(2)->create();

    $page = visit('/');
    clickOnce($page, 'button[aria-label="Notifications, 2 unread"]')
        ->waitForText('Mark all as read');
    $page->script(<<<'JS'
        function () {
            window.fetch = () => Promise.resolve(new Response(JSON.stringify({ message: 'The disk is full.' }), { status: 500 }));
        }
        JS);
    clickOnce($page, 'internal:role=button[name="Mark all as read"i]')
        ->waitForText('The disk is full.')
        ->assertPresent('button[aria-label="Notifications, 2 unread"]');

    expect(Alert::query()->unread()->count())->toBe(2);
});
