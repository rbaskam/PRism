<?php

use App\Models\GithubNotification;
use Tests\Browser\Support\FakeGithub;

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
    trackedRepository('acme/api');
    trackedRepository('acme/web');

    $this->github = (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat')),
            FakeGithub::pullRequest(102, 'Fix login redirect'),
        ])
        ->withPullRequests('acme/web', [FakeGithub::pullRequest(201, 'Redesign settings')])
        ->withNotification('1', 'review_requested', 'acme/api', 101, 'Add rate limiting')
        ->withNotification('2', 'mention', 'acme/web', 201, 'Redesign settings')
        ->withNotification('3', 'ci_activity', 'acme/api', 102, 'Fix login redirect')
        ->fake();
    syncFromGithub();
});

it('lists your unread GitHub notifications with a count for each reason', function () {
    visit('/inbox')
        ->assertSee('Add rate limiting')
        ->assertSee('Redesign settings')
        ->assertSee('Fix login redirect')
        ->assertVisible('internal:role=button[name="Unread 3"s]')
        ->assertSee('Review requested')
        ->assertSee('Mentioned')
        ->assertSee('CI')
        ->assertNoJavaScriptErrors();
});

it('filters notifications by reason and by search', function () {
    $page = visit('/inbox');
    clickOnce($page, 'button[aria-pressed]:has-text("Mentioned")')
        ->assertSee('Redesign settings')
        ->assertDontSee('Add rate limiting');
    clickOnce($page, 'All reasons')
        ->fill('[aria-label="Search notifications"]', 'login')
        ->assertSee('Fix login redirect')
        ->assertDontSee('Redesign settings')
        ->assertNoJavaScriptErrors();
});

it('marks a notification as read on GitHub', function () {
    $page = visit('/inbox');
    trackRequests($page);
    $page->hover('li:has-text("Redesign settings")');
    clickOnce($page, 'li:has-text("Redesign settings") button[title="Mark as read"]');
    waitForRequests($page);

    $page->navigate('/inbox')
        ->assertVisible('internal:role=button[name="Unread 2"s]')
        ->assertDontSee('Redesign settings')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('PATCH', '/notifications/threads/2'))->toHaveCount(1)
        ->and(GithubNotification::firstWhere('github_id', '2')->is_unread)->toBeFalse();
});

it('marks only what the filters show as read', function () {
    $page = visit('/inbox');
    clickOnce($page, 'button[aria-pressed]:has-text("Mentioned")')
        ->assertDontSee('Add rate limiting');
    clickOnce($page, 'internal:role=button[name="Mark 1 as read"s]')
        ->waitForText('1 notification marked as read.')
        ->assertVisible('internal:role=button[name="Unread 2"s]')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('PATCH', '/notifications/threads/2'))->toHaveCount(1)
        ->and($this->github->sent('PUT', '/notifications'))->toBe([])
        ->and(GithubNotification::query()->where('is_unread', true)->orderBy('github_id')->pluck('github_id')->all())->toBe(['1', '3']);
});

it('marks everything on the page as read on GitHub, and nothing that arrived since it was opened', function () {
    $page = visit('/inbox')->assertSee('Add rate limiting');
    $arrivedSince = GithubNotification::factory()->create(['github_updated_at' => '2026-10-13 09:30:00', 'subject_title' => 'Add an export']);
    trackRequests($page);
    clickOnce($page, 'internal:role=button[name="Mark all as read"i]');
    waitForRequests($page);

    $page->navigate('/inbox')
        ->assertSee('Add an export')
        ->assertVisible('internal:role=button[name="Unread 1"s]')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('PUT', '/notifications'))->toBe([['read' => true, 'last_read_at' => '2026-10-13T09:00:01Z']])
        ->and(GithubNotification::query()->where('is_unread', true)->pluck('id')->all())->toBe([$arrivedSince->id]);
});

it('says that it is marking the list as read, also right after you marked one notification', function () {
    $page = visit('/inbox')->assertSee('Add rate limiting');
    $page->script('() => { const send = XMLHttpRequest.prototype.send; XMLHttpRequest.prototype.send = function (...data) { setTimeout(() => send.apply(this, data), 1500); }; }');
    $page->hover('li:has-text("Redesign settings")');
    clickOnce($page, 'li:has-text("Redesign settings") button[title="Mark as read"]');
    clickOnce($page, 'internal:role=button[name="Mark all as read"i]');

    expect($page->script('new Promise((resolve) => setTimeout(() => resolve(document.body.innerText), 300))'))->toContain('Marking as read…');
    $page->waitForText('Mark all as read')
        ->assertVisible('internal:role=button[name="Unread 0"s]')
        ->assertNoJavaScriptErrors();
});

it('opens a pull request notification in the app', function () {
    clickOnce(visit('/inbox'), 'Add rate limiting')
        ->waitForText('Awaiting your review')
        ->assertPathBeginsWith('/pull-requests/')
        ->assertNoJavaScriptErrors();
});

it('opens from the header, which counts what is unread', function () {
    $page = visit('/')
        ->assertSee('Add rate limiting')
        ->assertAttribute('[data-header-link="inbox"]', 'aria-label', 'Inbox, 3 unread')
        ->assertSeeIn('[data-header-link="inbox"] [data-header-count]', '3')
        ->assertAttributeMissing('[data-header-link="inbox"]', 'aria-current');

    clickOnce($page, '[data-header-link="inbox"]')
        ->waitForText('Review requested')
        ->assertPathIs('/inbox')
        ->assertAttribute('[data-header-link="inbox"]', 'aria-current', 'page')
        ->assertNoJavaScriptErrors();
});
