<?php

use App\Actions\RecordReviewResult;
use App\Enums\AiTaskStatus;
use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Enums\FindingSeverity;
use App\Jobs\RunPullRequestReview;
use App\Models\CodeQuestion;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use App\Services\UpdateChecker;
use Illuminate\Support\Facades\Queue;
use Tests\Browser\Support\FakeGithub;

/**
 * Two tracked repositories whose pull requests involve the user ("octocat", in the acme/reviewers team) in every way
 * the dashboard counts, plus one pull request that doesn't involve them at all.
 */
function githubWithPullRequestsForOctocat(): FakeGithub
{
    return (new FakeGithub)
        ->withTeam('acme', 'reviewers')
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat')),
            FakeGithub::pullRequest(102, 'Fix login redirect', FakeGithub::requestedFromTeam('acme', 'reviewers')),
            FakeGithub::pullRequest(103, 'Upgrade Laravel', FakeGithub::reviewedBy('octocat', 'APPROVED')),
            FakeGithub::pullRequest(104, 'Tidy the README'),
        ])
        ->withPullRequests('acme/web', [
            FakeGithub::pullRequest(201, 'Redesign settings', ['author' => ['login' => 'octocat', 'avatarUrl' => null]]),
            FakeGithub::pullRequest(202, 'New onboarding flow', [
                ...FakeGithub::requestedFrom('octocat'),
                'isDraft' => true,
                'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['state' => 'FAILURE']]]]],
            ]),
            FakeGithub::pullRequest(203, 'Bump dependencies', FakeGithub::reviewedBy('octocat', 'CHANGES_REQUESTED')),
        ])
        ->fake();
}

/**
 * JavaScript that reads the sidebar's "Recently viewed" links as "title reference", top to bottom.
 */
function recentlyViewedLinks(): string
{
    return '[...document.querySelectorAll("[data-recent-pull-requests] a")].map((link) => link.innerText.replace(/\\s+/g, " ").trim())';
}

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
    trackedRepository('acme/api');
    trackedRepository('acme/web');
});

it('shows the pull requests from GitHub that involve you, with a count for each kind', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/');

    $page->assertSee('Add rate limiting')
        ->assertSee('Fix login redirect')
        ->assertSee('Upgrade Laravel')
        ->assertSee('Redesign settings')
        ->assertSee('New onboarding flow')
        ->assertSee('Bump dependencies')
        ->assertDontSee('Tidy the README')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Awaiting your review"]', '3')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Approved by you"]', '1')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="You requested changes"]', '1')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Your pull request"]', '1')
        ->assertSeeIn('[data-sidebar="menu-badge"]', '3')
        ->assertNoJavaScriptErrors();
});

it('keeps a pull request a teammate reviewed for your team in the list when you choose to, without counting it as awaiting', function () {
    app(AppSettings::class)->set(AppSettings::KEEP_ANSWERED_TEAM_REQUESTS, true);
    (new FakeGithub)
        ->withTeam('acme', 'reviewers')
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(105, 'Cache the feed', [
                ...FakeGithub::requestedFromTeam('acme', 'reviewers'),
                ...FakeGithub::reviewedBy('hubot', 'APPROVED'),
                'reviewRequests' => ['nodes' => []],
            ]),
        ])
        ->fake();
    syncFromGithub();

    $page = visit('/');

    $page->assertSee('Cache the feed')
        ->assertSee('via @acme/reviewers · reviewed by a teammate')
        ->assertNotPresent('[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertNoJavaScriptErrors();
});

it('counts a pull request whose approval GitHub dismissed as awaiting your review, and says why', function () {
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(106, 'Paginate the audit log', FakeGithub::reviewedBy('octocat', 'DISMISSED', 'oldsha')),
        ])
        ->fake();
    syncFromGithub();

    $page = visit('/');

    $page->assertSee('Paginate the audit log')
        ->assertSee('Your review was dismissed')
        ->assertSee('New commits since your review')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Awaiting your review"]', '1')
        ->assertSeeIn('[data-sidebar="menu-badge"]', '1')
        ->assertNoJavaScriptErrors();
});

it('lists pull requests assigned to you, mentioning you or that you commented on, each with its own filter', function () {
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(110, 'Tidy the logs', ['assignees' => ['nodes' => [['login' => 'octocat']]]]),
            FakeGithub::pullRequest(111, 'Add an audit trail'),
            FakeGithub::pullRequest(112, 'Bump the SDK'),
            FakeGithub::pullRequest(113, 'Rename a column'),
        ])
        ->withMentionIn('acme/api', 111)
        ->withCommentIn('acme/api', 112)
        ->fake();
    syncFromGithub();

    $page = visit('/');

    $page->assertSee('Tidy the logs')
        ->assertSee('Add an audit trail')
        ->assertSee('Bump the SDK')
        ->assertDontSee('Rename a column')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Assigned to you"]', '1')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Mentioned you"]', '1')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="You commented"]', '1')
        ->assertNotPresent('[aria-label="Filter by status"] button[title="Awaiting your review"]');
    clickOnce($page, '[aria-label="Filter by status"] button[title="Mentioned you"]')
        ->assertSee('Add an audit trail')
        ->assertDontSee('Tidy the logs')
        ->assertDontSee('Bump the SDK')
        ->assertNoJavaScriptErrors();
});

it('counts a review you started on GitHub and have not submitted as awaiting your review', function () {
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(114, 'Speed up the import', FakeGithub::pendingReviewBy('octocat')),
        ])
        ->fake();
    syncFromGithub();

    $page = visit('/');

    $page->assertSee('Speed up the import')
        ->assertSeeIn('[title="You started a review but haven\'t submitted it yet"]', 'Review not submitted')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Awaiting your review"]', '1')
        ->assertSeeIn('[data-sidebar="menu-badge"]', '1')
        ->assertNoJavaScriptErrors();
});

it('shows whether reviewers approved your pull requests or asked for changes', function () {
    $mine = ['author' => ['login' => 'octocat', 'avatarUrl' => null]];
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(107, 'Add audit log', [...$mine, 'reviewDecision' => 'APPROVED']),
            FakeGithub::pullRequest(108, 'Drop the legacy API', [...$mine, 'reviewDecision' => 'CHANGES_REQUESTED']),
            FakeGithub::pullRequest(109, 'Rename the settings page', [...$mine, 'reviewDecision' => 'REVIEW_REQUIRED']),
        ])
        ->fake();
    syncFromGithub();

    $page = visit('/');

    $page->assertSee('Rename the settings page')
        ->assertSeeIn('[title="Reviewers approved your pull request"]', 'Approved')
        ->assertSeeIn('[title="A reviewer asked for changes to your pull request"]', 'Changes requested')
        ->assertCount('[title="Reviewers approved your pull request"]', 1)
        ->assertCount('[title="A reviewer asked for changes to your pull request"]', 1)
        ->assertNoJavaScriptErrors();
});

it('cuts long branch names short before the repository and the author, and leaves the branches out when there is no room to read them', function () {
    trackedRepository('acme/customer-notification-preferences-service');
    (new FakeGithub)
        ->withPullRequests('acme/customer-notification-preferences-service', [
            FakeGithub::pullRequest(301, 'Send a weekly digest of unread notifications', [
                ...FakeGithub::requestedFrom('octocat'),
                'headRefName' => 'feature/API-1234_send_a_weekly_digest_of_unread_notifications_to_customers_who_have_not_signed_in_lately',
                'baseRefName' => 'release/2026.12_notification_preferences_and_weekly_digest_emails',
                'author' => ['login' => 'a-teammate-with-a-long-name', 'avatarUrl' => null],
            ]),
        ])
        ->fake();
    syncFromGithub();
    $branchesAre = 'getComputedStyle(document.querySelector("[data-pull-request-row] [data-branches] > span")).display';

    visit('/')
        ->resize(1512, 949)
        ->assertSeeIn('[data-pull-request-row] [data-repository]', 'acme/customer-notification-preferences-service')
        ->assertScript($branchesAre, 'flex')
        ->assertScript('(() => { const name = document.querySelector("[data-pull-request-row] [data-repository]"); return name.scrollWidth <= name.clientWidth; })()')
        ->assertScript(overflowingSideways('[data-pull-request-row]'), [])
        ->resize(960, 640)
        ->assertScript($branchesAre, 'none')
        ->assertScript(overflowingSideways('[data-pull-request-row]'), [])
        ->assertNoJavaScriptErrors();
});

it('syncs with GitHub when you come back to the app, e.g. after approving a pull request there', function () {
    $github = githubWithPullRequestsForOctocat();
    syncFromGithub();
    $page = visit('/')->assertSeeIn('[data-sidebar="menu-badge"]', '3');

    $github->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::reviewedBy('octocat', 'APPROVED'))]);
    $page->script('function () { window.dispatchEvent(new Event("focus")); }');

    $page->waitForText('Syncing…');
    expect($page->script(<<<'JS'
        function () {
            return new Promise((resolve) => {
                const started = performance.now();
                const check = () => {
                    const awaiting = document.querySelector('[data-sidebar="menu-badge"]')?.textContent.trim();

                    if (awaiting === '2' || performance.now() - started > 8000) {
                        resolve(awaiting);
                    } else {
                        setTimeout(check, 100);
                    }
                };

                check();
            });
        }
        JS))->toBe('2');
    $page->assertSeeIn('[aria-label="Filter by status"] button[title="Approved by you"]', '2')
        ->assertNoJavaScriptErrors();
});

it('narrows the list to one status when you click it, and back again', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = clickOnce(visit('/'), '[aria-label="Filter by status"] button[title="Awaiting your review"]');

    $page->assertSee('Showing 3 of 6 pull requests')
        ->assertSee('Add rate limiting')
        ->assertSee('Fix login redirect')
        ->assertSee('New onboarding flow')
        ->assertDontSee('Upgrade Laravel')
        ->assertDontSee('Redesign settings');

    clickOnce($page, '[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertSee('Showing 6 of 6 pull requests')
        ->assertNoJavaScriptErrors();
});

it('filters by search, repository and how your review was requested', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/');

    $page->fill('[aria-label="Search pull requests"]', 'login')
        ->assertSee('Fix login redirect')
        ->assertSee('Showing 1 of 6 pull requests');
    clickOnce($page, 'internal:role=button[name="Clear all"i]');

    $page->select('select[aria-label="Filter by repository"]', (string) Repository::firstWhere('name', 'web')->id)
        ->assertSee('Redesign settings')
        ->assertSee('Bump dependencies')
        ->assertDontSee('Add rate limiting');
    clickOnce($page, 'internal:role=button[name="Clear all"i]');

    $page->select('select[aria-label="Filter by how your review was requested"]', 'team:acme/reviewers')
        ->assertSee('Fix login redirect')
        ->assertSee('Showing 1 of 6 pull requests')
        ->assertNoJavaScriptErrors();
});

it('filters by status and hides drafts or shows only failing checks', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/');

    clickOnce($page, '[aria-label="Filter by status"] button[title="Approved by you"]');
    clickOnce($page, '[aria-label="Filter by status"] button[title="You requested changes"]')
        ->assertSee('Upgrade Laravel')
        ->assertSee('Bump dependencies')
        ->assertSee('Showing 2 of 6 pull requests');
    clickOnce($page, 'internal:role=button[name="Clear all"i]');

    clickOnce($page, 'Hide drafts')
        ->assertDontSee('New onboarding flow')
        ->assertSee('Showing 5 of 6 pull requests');
    clickOnce($page, 'Hide drafts');
    clickOnce($page, 'Failing checks')
        ->assertSee('New onboarding flow')
        ->assertSee('Showing 1 of 6 pull requests')
        ->assertNoJavaScriptErrors();
});

it('offers only the statuses that have pull requests, and keeps the one in use', function () {
    $github = (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat')),
            FakeGithub::pullRequest(103, 'Upgrade Laravel', FakeGithub::reviewedBy('octocat', 'APPROVED')),
        ])
        ->fake();
    syncFromGithub();

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertScript(
            '[...document.querySelectorAll(\'[aria-label="Filter by status"] button\')].map((chip) => chip.title)',
            ['Awaiting your review', 'Approved by you'],
        );
    clickOnce($page, '[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertSee('Showing 1 of 2 pull requests');

    // The review is approved on GitHub, so nothing awaits any more: the filter in use stays, to be turned off.
    $github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::reviewedBy('octocat', 'APPROVED')),
        FakeGithub::pullRequest(103, 'Upgrade Laravel', FakeGithub::reviewedBy('octocat', 'APPROVED')),
    ]);
    syncFromGithub();

    $page->refresh()
        ->assertSee('No pull requests match your filters')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Awaiting your review"]', '0');
    clickOnce($page, '[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertSee('Showing 2 of 2 pull requests')
        ->assertNotPresent('[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertNoJavaScriptErrors();
});

it('narrows the list to the pull requests that got commits after your review', function () {
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat')),
            FakeGithub::pullRequest(103, 'Upgrade Laravel', FakeGithub::reviewedBy('octocat', 'APPROVED', 'oldsha')),
            FakeGithub::pullRequest(105, 'Cache the feed', FakeGithub::reviewedBy('octocat', 'APPROVED')),
        ])
        ->fake();
    syncFromGithub();
    $newCommits = 'button[title="Only pull requests that got commits after your review"]';

    $page = visit('/')->assertSee('Cache the feed')
        ->assertSeeIn($newCommits, 'New commits 1');

    clickOnce($page, $newCommits)
        ->assertSee('Showing 1 of 3 pull requests')
        ->assertSee('Upgrade Laravel')
        ->assertDontSee('Cache the feed')
        ->assertDontSee('Add rate limiting')
        ->assertSeeIn('[aria-label="Active filters"]', 'New commits since your review');
    clickOnce($page, $newCommits)
        ->assertSee('Showing 3 of 3 pull requests')
        ->assertNoJavaScriptErrors();
});

it('leaves the new commits filter out when no pull request got commits after your review', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    visit('/')->assertSee('Upgrade Laravel')
        ->assertNotPresent('button[title="Only pull requests that got commits after your review"]')
        ->assertNoJavaScriptErrors();
});

it('explains what the page lists in a tooltip, and leaves the room to the list', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertDontSee('Open pull requests across your 2 tracked repositories');

    $page->hover('[data-page-help]')
        ->waitForText('Open pull requests across your 2 tracked repositories')
        ->assertNoJavaScriptErrors();
});

it('moves the times in the list and the sidebar on together as time passes', function () {
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat', now()->subHours(2)->toIso8601ZuluString())),
        ])
        ->fake();
    syncFromGithub();

    $page = visit('/')
        ->assertSeeIn('[data-pull-request-row]', 'Awaiting your review for 2 hours')
        ->assertSeeIn('[data-recently-added-pull-requests] a[title^="Add rate limiting"]', '2h');

    // Three hours pass with the window hidden. Its clock catches up when the window is shown again.
    $page->script('function () { const now = Date.now; Date.now = () => now() + 3 * 60 * 60 * 1000; document.dispatchEvent(new Event("visibilitychange")); }');

    $page->assertSeeIn('[data-pull-request-row]', 'Awaiting your review for 5 hours')
        ->assertSeeIn('[data-recently-added-pull-requests] a[title^="Add rate limiting"]', '5h')
        ->assertNoJavaScriptErrors();
});

it('says how long each review has waited for you, and lists the longest waits first when you sort by them', function () {
    $updated = fn (int $minutesAgo): array => ['updatedAt' => now()->subMinutes($minutesAgo)->toIso8601ZuluString()];
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', [...FakeGithub::requestedFrom('octocat', now()->subDays(3)->toIso8601ZuluString()), ...$updated(40)]),
            FakeGithub::pullRequest(102, 'Fix login redirect', [...FakeGithub::requestedFrom('octocat', now()->subHours(5)->toIso8601ZuluString()), ...$updated(30)]),
            // Asked on 1 October and approved the day after. GitHub has dismissed that approval since, so the pull
            // request waits again from a time nothing records.
            FakeGithub::pullRequest(106, 'Paginate the audit log', [
                ...FakeGithub::onceRequestedFrom('octocat'),
                ...FakeGithub::reviewedBy('octocat', 'DISMISSED', 'oldsha'),
                ...$updated(20),
            ]),
            // Asked on 1 October and answered with a comment the day after. It waits only on a review started since.
            FakeGithub::pullRequest(107, 'Cache the feed', [
                ...FakeGithub::onceRequestedFrom('octocat'),
                ...FakeGithub::reviewedBy('octocat', 'COMMENTED'),
                ...FakeGithub::pendingReviewBy('octocat'),
                ...$updated(15),
            ]),
            FakeGithub::pullRequest(103, 'Upgrade Laravel', [...FakeGithub::reviewedBy('octocat', 'APPROVED'), ...$updated(10)]),
        ])
        ->fake();
    syncFromGithub();
    $titles = '[...document.querySelectorAll("[data-pull-request-link]")].map((link) => link.textContent.trim())';

    $page = visit('/');

    $page->assertSeeIn('[data-pull-request-row]:has-text("Add rate limiting")', 'Awaiting your review for 3 days')
        ->assertSeeIn('[data-pull-request-row]:has-text("Fix login redirect")', 'Awaiting your review for 5 hours')
        ->assertSeeIn('[data-pull-request-row]:has-text("Paginate the audit log")', 'Awaiting your review')
        ->assertSeeIn('[data-pull-request-row]:has-text("Cache the feed")', 'Awaiting your review')
        ->assertCount('[data-review-waiting]', 2)
        ->assertScript($titles, ['Cache the feed', 'Paginate the audit log', 'Fix login redirect', 'Add rate limiting', 'Upgrade Laravel']);

    $page->select('select[aria-label="Sort pull requests"]', 'waiting')
        ->assertScript($titles, ['Add rate limiting', 'Fix login redirect', 'Cache the feed', 'Paginate the audit log', 'Upgrade Laravel'])
        ->assertNoJavaScriptErrors();
});

it('remembers your filters when you come back', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = clickOnce(visit('/'), 'Hide drafts');

    $page->refresh()
        ->assertSee('Showing 5 of 6 pull requests')
        ->assertDontSee('New onboarding flow')
        ->assertNoJavaScriptErrors();
});

it('groups the list by repository', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = clickOnce(visit('/'), 'Group by repository');

    $page->assertSee('2 awaiting')
        ->assertSee('1 approved')
        ->assertSee('1 awaiting')
        ->assertSee('Collapse all');
    clickOnce($page, 'Collapse all')
        ->assertDontSee('Add rate limiting')
        ->assertSee('Expand all')
        ->assertNoJavaScriptErrors();
});

it('pulls new review requests from GitHub when you click Sync', function () {
    $github = (new FakeGithub)->fake();
    syncFromGithub();
    $page = visit('/')->assertSee('Nothing needs you right now');

    $github->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat'))]);
    clickOnce($page, 'Sync with GitHub');

    $page->waitForText('Add rate limiting')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Awaiting your review"]', '1')
        ->assertNoJavaScriptErrors();
});

it('points out review requests in repositories you do not track', function () {
    (new FakeGithub)->withReviewRequestIn('acme/mobile')->fake();
    syncFromGithub();

    visit('/')
        ->assertSee("You have review requests in 1 repository you aren't tracking")
        ->assertSee('acme/mobile')
        ->assertSee('Track repositories')
        ->assertNoJavaScriptErrors();
});

it('asks you to choose repositories when you track none', function () {
    Repository::query()->update(['is_tracked' => false]);

    visit('/')
        ->assertSee("You aren't tracking any repositories yet")
        ->assertSee('Choose repositories')
        ->assertNoJavaScriptErrors();
});

it('snoozes a pull request out of the list and its counts, and brings it back', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/')->hover('div.group:has-text("Add rate limiting")');
    clickOnce($page, 'div.group:has-text("Add rate limiting") button[title="Snooze"]');
    clickOnce($page, 'internal:role=menuitem[name="For 1 week"i]')
        ->waitForText('Snoozed for a week.')
        ->assertDontSee('Add rate limiting')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Awaiting your review"]', '2')
        ->assertSeeIn('[data-sidebar="menu-badge"]', '2');
    clickOnce($page, 'button[aria-pressed]:has-text("Snoozed")')
        ->assertSee('Add rate limiting')
        ->assertSee('Snoozed until');

    expect(PullRequest::firstWhere('number', 101)->isSnoozed())->toBeTrue();

    clickOnce($page, 'div.group:has-text("Add rate limiting") button[title="Change or end the snooze"]');
    clickOnce($page, 'internal:role=menuitem[name="Unsnooze"i]')
        ->waitForText('No longer snoozed.')
        ->assertSeeIn('[data-sidebar="menu-badge"]', '3')
        ->assertNoJavaScriptErrors();

    expect(PullRequest::firstWhere('number', 101)->isSnoozed())->toBeFalse();
});

it('spells out which filters are hiding pull requests and removes them one at a time', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $web = Repository::firstWhere('name', 'web');

    $page = visit('/')->select('select[aria-label="Filter by repository"]', (string) $web->id);
    clickOnce($page, '[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertSeeIn('[aria-label="Active filters"]', 'Repository: acme/web')
        ->assertSeeIn('[aria-label="Active filters"]', 'Status: Awaiting')
        ->assertScript('getComputedStyle(document.querySelector(\'select[aria-label="Filter by repository"]\')).borderColor !== getComputedStyle(document.querySelector(\'select[aria-label="Sort pull requests"]\')).borderColor')
        ->assertSee('Showing 1 of 6 pull requests');

    clickOnce($page, '[aria-label="Active filters"] button[title^="Remove the filter “Repository"]')
        ->assertDontSeeIn('[aria-label="Active filters"]', 'Repository: acme/web')
        ->assertSeeIn('[aria-label="Active filters"]', 'Status: Awaiting')
        ->assertSee('Showing 3 of 6 pull requests');
    clickOnce($page, 'internal:role=button[name="Clear all"i]')
        ->assertMissing('[aria-label="Active filters"]')
        ->assertSee('Showing 6 of 6 pull requests')
        ->assertNoJavaScriptErrors();
});

it('says nothing needs you when your only pull requests were closed recently, and shows them on request', function () {
    (new FakeGithub)->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat'))])->fake();
    syncFromGithub();
    PullRequest::firstWhere('number', 101)->update(['state' => PullRequest::STATE_CLOSED, 'closed_at' => now()->subDay()]);

    $page = visit('/')
        ->assertSee('Nothing needs you right now')
        ->assertDontSee('No pull requests match your filters')
        ->assertSee('1 pull request was closed or merged recently.');
    clickOnce($page, 'Show recently closed')
        ->assertSee('Add rate limiting')
        ->assertNoJavaScriptErrors();
});

it('shows which recently closed pull requests were merged, there and on the pull request', function () {
    $github = (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::reviewedBy('octocat', 'APPROVED')),
            FakeGithub::pullRequest(102, 'Fix login redirect', ['author' => ['login' => 'octocat', 'avatarUrl' => null]]),
        ])
        ->fake();
    syncFromGithub();
    $github->merge('acme/api', 101)->close('acme/api', 102);
    syncFromGithub();

    $page = visit('/')->assertSee('2 pull requests were closed or merged recently.');
    clickOnce($page, 'Show recently closed')
        ->assertSeeIn('div.group:has(a[title="Add rate limiting"])', 'Merged')
        ->assertDontSeeIn('div.group:has(a[title="Add rate limiting"])', 'Closed')
        ->assertSeeIn('div.group:has(a[title="Fix login redirect"])', 'Closed')
        ->assertDontSeeIn('div.group:has(a[title="Fix login redirect"])', 'Merged');
    clickOnce($page, 'a[title="Add rate limiting"]')
        ->waitForText('Review history')
        ->assertSeeIn('header:has(h1)', 'Merged')
        ->assertNoJavaScriptErrors();

    expect(PullRequest::firstWhere('number', 101)->merged_at)->not->toBeNull()
        ->and(PullRequest::firstWhere('number', 102)->merged_at)->toBeNull();
});

it('moves between pull requests with j, k and the arrow keys, and opens the focused one with Enter', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/')->assertSee('Add rate limiting');

    $page->keys('[aria-label="Search pull requests"]', 'j')
        ->assertScript('document.activeElement?.getAttribute("aria-label")', 'Search pull requests')
        ->clear('[aria-label="Search pull requests"]')
        ->keys('[aria-label="Search pull requests"]', 'Escape')
        ->keys('#app', 'j')
        ->keys(':focus', ['j', 'ArrowDown', 'k'])
        ->assertScript('[...document.querySelectorAll("[data-pull-request-link]")].indexOf(document.activeElement)', 1)
        ->assertScript('document.activeElement.closest("[data-pull-request-row]").matches(":has([data-pull-request-link]:focus-visible)")', true)
        ->assertScript('getComputedStyle(document.activeElement.closest("[data-pull-request-row]")).boxShadow !== "none"', true);

    $path = parse_url($page->script('document.activeElement.href'), PHP_URL_PATH);

    $page->keys(':focus', 'Enter')
        ->waitForText('Files changed')
        ->assertPathIs($path)
        ->assertNoJavaScriptErrors();
});

it('jumps to a pull request from the quick switcher, using only the keyboard', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 202);

    $page = visit('/')->assertSee('Add rate limiting');

    $page->keys('#app', 'Control+k')
        ->fill('[role="combobox"]', 'acme/web');
    $page->text('internal:role=option[name="New onboarding flow"i]');

    $page->assertSeeIn('[role="listbox"]', 'Redesign settings')
        ->assertDontSeeIn('[role="listbox"]', 'Add rate limiting')
        ->keys('[role="combobox"]', ['ArrowDown', 'ArrowDown', 'ArrowUp'])
        ->assertAttribute('[role="combobox"]', 'aria-activedescendant', 'quick-switcher-option-1')
        ->assertAttribute('#quick-switcher-option-1', 'aria-selected', 'true')
        ->fill('[role="combobox"]', 'web onboarding someone')
        ->assertAttribute('[role="combobox"]', 'aria-activedescendant', 'quick-switcher-option-0')
        ->assertSeeIn('#quick-switcher-option-0', 'New onboarding flow')
        ->assertSeeIn('#quick-switcher-option-0', 'acme/web')
        ->assertSeeIn('#quick-switcher-option-0', 'Awaiting your review')
        ->assertMissing('#quick-switcher-option-1')
        ->keys('[role="combobox"]', 'Enter')
        ->waitForText('Files changed')
        ->assertPathIs("/pull-requests/{$pullRequest->id}")
        ->assertNoJavaScriptErrors();
});

it('says when nothing matches in the quick switcher', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/')->assertSee('Add rate limiting');

    $page->keys('#app', 'Control+k')
        ->fill('[role="combobox"]', 'acme/web');
    $page->text('internal:role=option[name="New onboarding flow"i]');

    $page->fill('[role="combobox"]', 'no such thing')
        ->assertSee('Nothing matches “no such thing”')
        ->assertAttributeMissing('[role="combobox"]', 'aria-activedescendant')
        ->assertNoJavaScriptErrors();
});

it('says what changed after an update, with the button that closes it ready to press', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    app(AppSettings::class)->set(UpdateChecker::LAST_SEEN_VERSION, '0.35.0');
    config(['prism.version' => '0.36.0']);

    $page = visit('/')
        ->assertSee("What's new in PRism v0.36.0")
        ->assertScript('document.activeElement.textContent.trim()', 'Got it');
    trackRequests($page);
    $page->keys('internal:role=button[name="Got it"s]', 'Enter')
        ->assertMissing('[role="dialog"]');
    waitForRequests($page);

    $page->navigate('/')
        ->assertSee('Add rate limiting')
        ->assertDontSee("What's new in PRism")
        ->assertNoJavaScriptErrors();
});

it('shows counts as dots and keeps search in reach when the sidebar is collapsed to icons', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertMissing('[data-collapsed-badge]')
        ->keys('#app', 'Control+b')
        ->assertScript('document.querySelector("[data-collapsible]")?.dataset.collapsible', 'icon')
        ->assertVisible('[data-collapsed-badge]')
        ->assertMissing('[data-sidebar="menu-badge"]')
        ->assertMissing('[data-sidebar="header"] a span')
        ->assertScript('document.querySelector("[data-collapsed-badge]").textContent.trim()', '3 awaiting your review');

    clickOnce($page, 'internal:role=button[name="Search…"s]')
        ->fill('[role="combobox"]', 'lock')
        ->keys('[role="combobox"]', 'Enter')
        ->waitForText('Require a PIN to open')
        ->assertPathIs('/settings/security')
        ->assertNoJavaScriptErrors();
});

it('lists the pull requests you opened recently in the sidebar, newest first, until you clear them', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $rateLimiting = PullRequest::firstWhere('number', 101);
    $onboarding = PullRequest::firstWhere('number', 202);

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertSeeIn('[data-recent-pull-requests]', 'Pull requests you open appear here.')
        ->assertMissing('internal:role=button[name="Clear recently viewed pull requests"s]')
        ->navigate("/pull-requests/{$rateLimiting->id}")
        ->waitForText('Files changed');
    $this->travel(1)->minute();
    $page->navigate("/pull-requests/{$onboarding->id}")
        ->waitForText('Files changed')
        ->assertSeeIn('[data-recent-pull-requests]', 'Recently viewed')
        ->assertScript(recentlyViewedLinks(), ['New onboarding flow #202 · Draft · web', 'Add rate limiting #101 · api'])
        ->assertAttribute('[data-recent-pull-requests] a[aria-current="page"]', 'title', 'New onboarding flow (acme/web#202)');
    $this->travel(1)->minute();

    clickOnce($page, '[data-recent-pull-requests] a[title^="Add rate limiting"]')
        ->waitForText('Files changed')
        ->assertPathIs("/pull-requests/{$rateLimiting->id}")
        ->assertScript(recentlyViewedLinks(), ['Add rate limiting #101 · api', 'New onboarding flow #202 · Draft · web'])
        ->assertSeeIn('[data-recent-pull-requests] a[aria-current="page"]', 'Add rate limiting');

    trackRequests($page);
    clickOnce($page, 'internal:role=button[name="Clear recently viewed pull requests"s]');
    waitForRequests($page);

    $page->assertSeeIn('[data-recent-pull-requests]', 'Pull requests you open appear here.')
        ->assertCount('[data-recent-pull-requests] a', 0)
        ->assertNoJavaScriptErrors();
    expect(PullRequest::query()->whereNotNull('last_viewed_at')->count())->toBe(0);
});

it('marks pull requests with new AI findings in the list and the sidebar until you open them', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $rateLimiting = PullRequest::firstWhere('number', 101);
    PullRequest::firstWhere('number', 102)->update(['last_viewed_at' => now()->subHours(2)]);
    $rateLimiting->update(['last_viewed_at' => now()->subHour()]);
    app(RecordReviewResult::class)->handle(ReviewRun::factory()->for($rateLimiting)->create(), [
        'summary' => 'One problem.',
        'verdict' => 'request_changes',
        'findings' => [['category' => 'security', 'severity' => 'high', 'path' => 'app/Limits.php', 'line' => 3, 'title' => 'Limit can be bypassed', 'body' => 'Check the header.']],
        'previous_findings' => [],
    ]);

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertCount('[data-pull-request-row] [data-unseen-findings]', 1)
        ->assertSeeIn('[data-pull-request-row]:has([data-unseen-findings])', 'Add rate limiting')
        ->assertCount('[data-recent-pull-requests] [data-unseen-findings]', 1)
        ->assertSeeIn('[data-recent-pull-requests] a:has([data-unseen-findings])', 'Add rate limiting');

    clickOnce($page, '[data-pull-request-row]:has([data-unseen-findings]) [data-pull-request-link]')
        ->waitForText('Limit can be bypassed')
        ->assertCount('[data-unseen-findings]', 0)
        ->navigate('/')
        ->assertSee('Add rate limiting')
        ->assertCount('[data-unseen-findings]', 0)
        ->assertNoJavaScriptErrors();
});

it('says on the list, the repository and the pull request that Claude is reviewing, and counts open findings by severity', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $review = ReviewRun::factory()->for(PullRequest::firstWhere('number', 101))->create();
    ReviewFinding::factory()->for($review)->count(3)->sequence(
        ['severity' => FindingSeverity::High],
        ['severity' => FindingSeverity::Critical],
        ['severity' => FindingSeverity::High],
    )->create();
    ReviewRun::factory()->running()->for(PullRequest::firstWhere('number', 102))->create();
    ReviewRun::factory()->queued()->for(PullRequest::firstWhere('number', 202))->create();

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertSeeIn('[data-ai-reviews-running]', 'AI review running · 1 queued')
        ->assertSeeIn('[data-pull-request-row]:has-text("Fix login redirect")', 'AI reviewing…')
        ->assertSeeIn('[data-pull-request-row]:has-text("New onboarding flow")', 'AI review queued')
        ->assertSeeIn('[data-open-findings]', '3 AI findings · 3 unread')
        ->assertScript(
            '[...document.querySelectorAll("[data-finding-severities] > *")].map((badge) => badge.textContent.replace(/\\s+/g, " ").trim())',
            ['1 Critical', '2 High'],
        );

    clickOnce($page, '#group-by-repository')
        ->assertScript(
            '[...document.querySelectorAll("[data-ai-reviews-running]")].map((badge) => badge.textContent.trim()).sort()',
            ['AI review queued', 'AI review running'],
        )
        ->assertNoJavaScriptErrors();
});

it('reviews several pull requests with AI at once, leaving out the ones Claude is already reviewing', function () {
    Queue::fake([RunPullRequestReview::class]);
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $alreadyReviewing = ReviewRun::factory()->running()->for(PullRequest::firstWhere('number', 102))->create();

    $page = clickOnce(visit('/'), 'button[title="Select pull requests to review them with AI"]')
        ->assertSeeIn('[data-selection-bar]', 'Select all 6, or pick pull requests to review with AI');

    clickOnce($page, '[aria-label="Select #101 Add rate limiting"]');
    // Clicking anywhere on a row that isn't a link or a button selects it instead of opening it.
    clickOnce($page, '[data-pull-request-row]:has-text("Fix login redirect") time')
        ->assertAttribute('[data-pull-request-row]:has-text("Fix login redirect")', 'data-selected', 'true')
        ->assertSeeIn('[data-selection-bar]', '2 of 6 selected');

    clickOnce($page, 'internal:role=button[name="Review 2 with AI"s]')
        ->assertSee('Review 2 pull requests with AI?')
        ->assertSeeIn('[data-bulk-review-list] li:has-text("Fix login redirect")', 'Already reviewing')
        ->assertSee('1 already has an AI review running and is left out.')
        ->assertSelected('[role="dialog"] select', 'medium');

    $page->select('[role="dialog"] select', 'low');
    trackRequests($page);
    clickOnce($page, 'internal:role=button[name="Start 1 review"s]');
    waitForRequests($page);

    $page->assertSee('AI review started for 1 pull request.')
        ->assertMissing('[data-selection-bar]')
        ->assertMissing('[aria-label="Select #101 Add rate limiting"]')
        ->assertSeeIn('[data-pull-request-row]:has-text("Add rate limiting")', 'AI review queued')
        ->assertNoJavaScriptErrors();

    expect(PullRequest::firstWhere('number', 101)->reviewRuns()->sole())
        ->status->toBe(AiTaskStatus::Queued)
        ->effort->toBe(ClaudeEffort::Low)
        ->ultracode->toBeFalse()
        ->and(PullRequest::firstWhere('number', 102)->reviewRuns()->sole()->is($alreadyReviewing))->toBeTrue();
    Queue::assertPushed(RunPullRequestReview::class, 1);
});

it('selects every pull request in a repository from its heading, and asks you to connect Claude before reviewing them', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    $page = clickOnce(visit('/'), '#group-by-repository');
    clickOnce($page, 'button[title="Select pull requests to review them with AI"]');
    clickOnce($page, '[aria-label="Select every pull request in acme/api"]')
        ->assertSeeIn('[data-selection-bar]', '3 of 6 selected')
        ->assertAttribute('[aria-label="Select every pull request in acme/api"]', 'data-state', 'checked')
        ->assertAttribute('#select-all-pull-requests', 'data-state', 'indeterminate')
        ->assertVisible('[data-selection-bar] button[disabled]:has-text("Review with AI")');

    clickOnce($page, '[aria-label="Select #103 Upgrade Laravel"]')
        ->assertAttribute('[aria-label="Select every pull request in acme/api"]', 'data-state', 'indeterminate')
        ->assertSeeIn('[data-selection-bar]', '2 of 6 selected');

    clickOnce($page, '[data-selection-bar] >> internal:role=button[name="Cancel"s]')
        ->assertMissing('[data-selection-bar]')
        ->assertMissing('[aria-label="Select every pull request in acme/api"]')
        ->assertNoJavaScriptErrors();
});

it('lists the pull requests that were just added in the sidebar, and hides either list when you turn it off', function () {
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', [
                ...FakeGithub::requestedFrom('octocat'),
                'reviewRequestedEvents' => ['nodes' => [[
                    'createdAt' => now()->subHours(2)->toIso8601String(),
                    'requestedReviewer' => ['__typename' => 'User', 'login' => 'octocat'],
                ]]],
            ]),
            FakeGithub::pullRequest(102, 'Fix login redirect', FakeGithub::requestedFrom('octocat')),
        ])
        ->withPullRequests('acme/web', [
            FakeGithub::pullRequest(201, 'Redesign settings', [
                'author' => ['login' => 'octocat', 'avatarUrl' => null],
                'createdAt' => now()->subDay()->toIso8601String(),
            ]),
        ])
        ->fake();
    syncFromGithub();
    $settings = PullRequest::firstWhere('number', 201);

    $page = visit('/')->assertSee('Fix login redirect')
        ->assertSeeIn('[data-recently-added-pull-requests]', 'Recently added')
        ->assertScript(
            '[...document.querySelectorAll("[data-recently-added-pull-requests] a")].map((link) => link.title)',
            ['Add rate limiting (acme/api#101)', 'Redesign settings (acme/web#201)'],
        )
        ->assertSeeIn('[data-recently-added-pull-requests] a[title^="Add rate limiting"]', '2h');

    clickOnce($page, '[data-recently-added-pull-requests] a[title^="Redesign settings"]')
        ->waitForText('Files changed')
        ->assertPathIs("/pull-requests/{$settings->id}")
        ->assertSeeIn('[data-recent-pull-requests]', 'Redesign settings')
        ->navigate('/settings/appearance')
        ->assertSee('Choose which lists of pull requests the sidebar shows.');
    clickOnce($page, '#sidebar-recently-added')
        ->assertMissing('[data-recently-added-pull-requests]')
        ->assertVisible('[data-recent-pull-requests]');
    clickOnce($page, '#sidebar-recently-viewed')
        ->assertMissing('[data-recent-pull-requests]')
        ->navigate('/')
        ->assertSee('Fix login redirect')
        ->assertMissing('[data-recently-added-pull-requests]')
        ->assertMissing('[data-recent-pull-requests]')
        ->assertNoJavaScriptErrors();
});

it('says nothing was added when no pull request came to involve you in the last week', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    visit('/')->assertSee('Add rate limiting')
        ->assertSeeIn('[data-recently-added-pull-requests]', 'Nothing new in the last week.')
        ->assertCount('[data-recently-added-pull-requests] a', 0)
        ->assertNoJavaScriptErrors();
});

it('shows what Claude is working on and what waits for a runner, and opens the pull request it is for', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();
    $settings = PullRequest::firstWhere('number', 201);
    ReviewRun::factory()->running()->for(PullRequest::firstWhere('number', 102))->create();
    CodeQuestion::factory()->queued()->for($settings)->create();

    $page = visit('/')->assertSee('Add rate limiting')
        ->assertSeeIn('[data-claude-activity]', 'Claude: 1 running, 1 waiting');

    clickOnce($page, '[data-claude-activity] button')
        ->assertSeeIn('[role="menu"]', '1 of 2 runners busy')
        ->assertSeeIn('[role="menu"]', 'Reviewing · acme/api#102')
        ->assertSeeIn('[role="menu"]', 'Free runner')
        ->assertSeeIn('[role="menu"]', 'Waiting for a runner')
        ->assertSeeIn('[role="menu"]', 'Question · acme/web#201');
    clickOnce($page, '[role="menu"] a[href*="tab=questions"]')
        ->waitForText('Files changed')
        ->assertPathIs("/pull-requests/{$settings->id}")
        ->assertPresent('[role="tab"][data-state="active"]:has-text("Questions")')
        ->assertNoJavaScriptErrors();
});

it('leaves Claude out of the sidebar while it has nothing to do', function () {
    githubWithPullRequestsForOctocat();
    syncFromGithub();

    visit('/')->assertSee('Add rate limiting')
        ->assertMissing('[data-claude-activity]')
        ->assertMissing('[data-ai-reviews-running]')
        ->assertNoJavaScriptErrors();
});

it('lists reviews waiting for you first, also for someone whose saved sort was the old default', function (?string $savedFilters, array $expected) {
    $updated = fn (int $minutesAgo): array => ['updatedAt' => now()->subMinutes($minutesAgo)->toIso8601ZuluString()];
    (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', [...FakeGithub::requestedFrom('octocat'), ...$updated(60)]),
            FakeGithub::pullRequest(103, 'Upgrade Laravel', [...FakeGithub::reviewedBy('octocat', 'APPROVED'), ...$updated(10)]),
        ])
        ->fake();
    syncFromGithub();
    $page = visit('/');

    if ($savedFilters !== null) {
        $page->assertSee('Upgrade Laravel')
            ->script("localStorage.setItem('prism:pull-request-filters:dashboard', '{$savedFilters}')");
        $page = $page->refresh();
    }

    $page->assertScript('[...document.querySelectorAll("[data-pull-request-link]")].map((link) => link.textContent.trim())', $expected)
        ->assertNoJavaScriptErrors();
})->with([
    'nothing saved' => [null, ['Add rate limiting', 'Upgrade Laravel']],
    'the old default was saved' => ['{"sort":"updated"}', ['Add rate limiting', 'Upgrade Laravel']],
    'recently updated was chosen since' => ['{"sort":"updated","sortsAwaitingFirst":true}', ['Upgrade Laravel', 'Add rate limiting']],
]);

it('asks you to reconnect on every page while GitHub refuses the token', function () {
    GithubAccount::query()->update(['token_rejected_at' => now()]);

    $page = visit('/inbox')->assertSeeIn('[data-reconnect-github]', 'GitHub no longer accepts your token.');
    clickOnce($page, '[data-reconnect-github] a')
        ->assertPathIs(route('onboarding.github', absolute: false))
        ->assertNoJavaScriptErrors();
});
