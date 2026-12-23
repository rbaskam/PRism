<?php

use App\Enums\AiTaskStatus;
use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Enums\CodeChangeStatus;
use App\Enums\CommentKind;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Jobs\MakeCodeChanges;
use App\Jobs\RunPullRequestReview;
use App\Models\CodeChange;
use App\Models\CodeQuestion;
use App\Models\PendingReviewComment;
use App\Models\PullRequest;
use App\Models\PullRequestFileView;
use App\Models\ReplyDraft;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\Queue;
use Native\Desktop\Facades\Shell;
use Pest\Browser\Api\AwaitableWebpage;
use Tests\Browser\Support\FakeGithub;

/**
 * JavaScript that waits for smooth scrolling to settle, then says whether the sticky "Changed files" toolbar is
 * just below the pull request's bar at the top of the window, with the given file's card just below it.
 */
function fileIsJustBelowTheToolbar(string $path): string
{
    return <<<JS
        function () {
            return new Promise((resolve) => {
                const started = performance.now();
                const check = () => {
                    const toolbar = document.querySelector('[role="toolbar"][aria-label="Changed files"]').getBoundingClientRect();
                    const file = document.querySelector('[data-file-path="{$path}"]').getBoundingClientRect();
                    const bar = document.querySelector('[data-pull-request-bar]')?.getBoundingClientRect();
                    const aligned = bar?.top === 0 && Math.abs(toolbar.top - bar.bottom) < 2 && Math.abs(file.top - toolbar.bottom - 8) <= 4;

                    if (aligned || performance.now() - started > 3000) {
                        resolve(aligned);
                    } else {
                        requestAnimationFrame(check);
                    }
                };

                check();
            });
        }
        JS;
}

/**
 * JavaScript that waits up to five seconds for an element to appear, e.g. syntax colours that load after the diff.
 */
function elementAppears(string $selector): string
{
    $selector = json_encode($selector);

    return <<<JS
        function () {
            return new Promise((resolve) => {
                const started = performance.now();
                const check = () => {
                    if (document.querySelector({$selector})) {
                        resolve(true);
                    } else if (performance.now() - started > 5000) {
                        resolve(false);
                    } else {
                        setTimeout(check, 50);
                    }
                };

                check();
            });
        }
        JS;
}

/**
 * JavaScript that waits up to eight seconds for an element to go away, e.g. a meme reaction hiding itself.
 */
function elementDisappears(string $selector): string
{
    $selector = json_encode($selector);

    return <<<JS
        function () {
            return new Promise((resolve) => {
                const started = performance.now();
                const check = () => {
                    if (!document.querySelector({$selector})) {
                        resolve(true);
                    } else if (performance.now() - started > 8000) {
                        resolve(false);
                    } else {
                        setTimeout(check, 100);
                    }
                };

                check();
            });
        }
        JS;
}

/**
 * JavaScript that tells whether the user can read or click the first element shown that matches the selector: it's
 * inside the window and nothing covers it.
 */
function isInSight(string $selector): string
{
    $selector = json_encode($selector);

    return <<<JS
        () => {
            const element = [...document.querySelectorAll({$selector})].find((candidate) => candidate.checkVisibility());
            const { left, top, width, height } = element.getBoundingClientRect();

            return element.contains(document.elementFromPoint(left + width / 2, top + height / 2));
        }
        JS;
}

/**
 * Drag across the code of a line in the diff, e.g. to copy it.
 */
function dragAcrossCode(AwaitableWebpage $page, string $path, int $line): AwaitableWebpage
{
    $code = json_encode("[data-path=\"{$path}\"][data-line=\"{$line}\"] span.whitespace-pre");
    $page->script(<<<JS
        () => {
            const code = document.querySelector({$code});

            window.getSelection().selectAllChildren(code);
            code.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }));
        }
        JS);

    return $page;
}

/**
 * Hold back what the page sends to be saved or posted, as a slow connection does, until releaseChanges().
 */
function holdChanges(AwaitableWebpage $page): void
{
    $page->script(<<<'JS'
        function () {
            const send = window.fetch;
            const held = [];

            window.fetch = (url, options) =>
                (options?.method ?? 'GET') === 'GET' ? send(url, options) : new Promise((resolve) => held.push(() => resolve(send(url, options))));
            window.__releaseChanges = () => {
                window.fetch = send;
                held.forEach((release) => release());
            };
        }
        JS);
}

function releaseChanges(AwaitableWebpage $page): AwaitableWebpage
{
    $page->script('function () { window.__releaseChanges(); }');

    return $page;
}

/**
 * A file of 12 lines where only lines 2 and 11 changed, so lines 4 to 8 are hidden between its two hunks.
 */
function withConfigFileChangedInTwoPlaces(FakeGithub $github): void
{
    $lines = array_map(fn (int $number): string => "line {$number}", range(1, 12));

    $github
        ->withFiles('acme/api', 101, [[
            'filename' => 'config/limits.php',
            'additions' => 2,
            'deletions' => 2,
            'patch' => "@@ -1,3 +1,3 @@\n line 1\n-old 2\n+line 2\n line 3\n@@ -9,4 +9,4 @@\n line 9\n line 10\n-old 11\n+line 11\n line 12",
        ]])
        ->withFileContent('config/limits.php', implode("\n", $lines)."\n");
}

/**
 * Give pull request 101 names that are too long for one line of a dialog or a card and have nowhere to break: its
 * title and branch, the file and title of an AI finding, a comment waiting in your review and a review thread.
 */
function pullRequestWithLongNames(FakeGithub $github): PullRequest
{
    $name = 'RateLimitExceededResponseFactoryWithRetryAfterHeaderAndProblemDetailsBodyForJsonAndHtmlClients';
    $path = "app/Http/Middleware/RateLimiting/{$name}.php";

    $github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(101, "Return {$name} when a client is over its limit", [
            ...FakeGithub::requestedFrom('octocat'),
            'headRefName' => 'feature/API-1234_return_a_problem_details_response_with_a_retry_after_header_when_the_limit_is_exceeded',
            'reviewThreads' => ['nodes' => [FakeGithub::reviewThread($path, 2, FakeGithub::comment('hubot', "Rename {$name}, please."))]],
        ]),
    ]);
    syncFromGithub();

    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewFinding::factory()->for(ReviewRun::factory()->for($pullRequest)->create())->create([
        'title' => "`handle()` never reaches `{$name}`",
        'path' => $path,
        'line' => 24,
    ]);
    PendingReviewComment::factory()->for($pullRequest)->create(['path' => $path, 'line' => 2, 'body' => "Rename {$name}, please."]);

    return $pullRequest;
}

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
    trackedRepository('acme/api');

    $this->github = (new FakeGithub)
        ->withPullRequests('acme/api', [
            FakeGithub::pullRequest(101, 'Add rate limiting', [
                ...FakeGithub::requestedFrom('octocat'),
                'bodyHTML' => '<p>Limits each client to 60 requests a minute.</p>',
                'conversation' => ['nodes' => [FakeGithub::comment('hubot', 'Should the limit be configurable?')]],
                'labels' => ['nodes' => [['name' => 'backend', 'color' => '0e8a16']]],
            ]),
        ])
        ->withFiles('acme/api', 101, [
            ['filename' => 'app/Http/Middleware/RateLimit.php', 'status' => 'added', 'additions' => 2, 'patch' => "@@ -0,0 +1,2 @@\n+<?php\n+// limit requests"],
        ])
        ->fake();
    syncFromGithub();
});

it('shows the pull request with its conversation loaded from GitHub', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Add rate limiting')
        ->assertSee('Awaiting your review')
        ->assertSee('backend')
        ->assertSeeIn('header [data-review-waiting]', 'Your review was requested')
        ->assertSee("Claude's changes")
        ->click('internal:role=tab[name="Conversation"i]')
        ->waitForText('Should the limit be configurable?')
        ->assertSee('hubot')
        ->click('internal:role=tab[name="Description"i]')
        ->assertSee('Limits each client to 60 requests a minute.')
        ->assertNoJavaScriptErrors();
});

it('shows on your own pull request whether reviewers approved it', function () {
    $this->github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(102, 'Cache the feed', ['author' => ['login' => 'octocat', 'avatarUrl' => null], 'reviewDecision' => 'APPROVED']),
    ]);
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 102);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Your pull request')
        ->assertSeeIn('header [title="Reviewers approved your pull request"]', 'Approved')
        ->assertNoJavaScriptErrors();
});

it('says how long ago your review was asked for', function () {
    $this->github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(103, 'Fix login redirect', FakeGithub::requestedFrom('octocat', now()->subDays(3)->toIso8601ZuluString())),
    ]);
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 103);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('header [data-review-waiting]', 'Your review was requested 3 days ago')
        ->assertNoJavaScriptErrors();
});

it('says once that your review was asked for, through which team, and who else was asked', function () {
    $team = FakeGithub::requestedFromTeam('acme', 'reviewers');
    $hubot = FakeGithub::requestedFrom('hubot');
    $this->github->withTeam('acme', 'reviewers')->withPullRequests('acme/api', [
        FakeGithub::pullRequest(104, 'Paginate the audit log', [
            'reviewRequests' => ['nodes' => [...$team['reviewRequests']['nodes'], ...$hubot['reviewRequests']['nodes']]],
            'reviewRequestedEvents' => ['nodes' => [...$team['reviewRequestedEvents']['nodes'], ...$hubot['reviewRequestedEvents']['nodes']]],
        ]),
    ]);
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 104);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('[data-review-requests]', 'Your review was requested through @acme/reviewers')
        ->assertSeeIn('[data-review-requests]', 'Also requested from')
        ->assertSeeIn('[data-review-requests]', '@hubot')
        ->assertDontSeeIn('[data-review-requests]', 'you via')
        ->assertNoJavaScriptErrors();
});

it('lists who was asked to review a pull request that is not waiting for you', function () {
    $this->github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(105, 'Cache the feed', [...FakeGithub::requestedFrom('hubot'), 'author' => ['login' => 'octocat', 'avatarUrl' => null]]),
    ]);
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 105);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('[data-review-requests]', 'Review requested from')
        ->assertSeeIn('[data-review-requests]', '@hubot')
        ->assertNotPresent('[data-review-waiting]')
        ->assertNoJavaScriptErrors();
});

it('loads the changed files from GitHub when you open the tab', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('app/Http/Middleware/RateLimit.php')
        ->assertSee('// limit requests')
        ->assertNoJavaScriptErrors();
});

it('comments on a line in the diff and shows the thread under it', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $file = 'section[data-file-path="app/Http/Middleware/RateLimit.php"]';

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Make the limit configurable per client.');
    clickOnce($page, "{$file} button[type=\"submit\"]")
        ->waitForText('Comment added.')
        ->waitForText('Make the limit configurable per client.')
        ->assertSeeIn($file, 'Make the limit configurable per client.')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments'))->toBe([[
        'body' => 'Make the limit configurable per client.',
        'commit_id' => 'headsha',
        'path' => 'app/Http/Middleware/RateLimit.php',
        'line' => 2,
        'side' => 'RIGHT',
    ]]);
});

it('approves the pull request on GitHub and takes it out of your queue', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}");
    clickOnce($page, 'internal:role=button[name="Approve"s]')
        ->assertSee('Submit your review');
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->waitForText('Approved by you')
        ->assertMissing('[data-meme-reaction]')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/reviews'))->toHaveCount(1)
        ->and($this->github->sent('POST', '/repos/acme/api/pulls/101/reviews')[0]['event'])->toBe('APPROVE');

    $page->navigate('/')
        ->assertSeeIn('[aria-label="Filter by status"] button[title="Approved by you"]', '1')
        ->assertNotPresent('[aria-label="Filter by status"] button[title="Awaiting your review"]')
        ->assertNoJavaScriptErrors();
});

it('opens a dialog in the middle of the window, rising a little as it appears', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}");
    clickOnce($page, 'internal:role=button[name="Approve"s]')
        ->assertSee('Submit your review')
        ->assertScript(<<<'JS'
            function () {
                const dialog = document.querySelector('[role="dialog"]');

                // Play the opening animation again and stop it on its first frame.
                dialog.style.animationName = 'none';
                dialog.getBoundingClientRect();
                dialog.style.animationName = '';
                const opening = dialog.getAnimations().find((animation) => animation.animationName === 'enter');
                opening.pause();
                opening.currentTime = 0;

                const box = dialog.getBoundingClientRect();
                const right = (box.left + box.width / 2 - window.innerWidth / 2) / window.innerWidth;
                const down = (box.top + box.height / 2 - window.innerHeight / 2) / window.innerHeight;
                opening.finish();

                return Math.abs(right) < 0.01 && down > 0 && down < 0.05 ? 'starts just below the middle' : `starts ${right} right, ${down} down`;
            }
            JS, 'starts just below the middle')
        ->assertNoJavaScriptErrors();
});

it('reacts with a meme when you approve with meme reactions on', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = clickOnce(visit('/settings/appearance'), '#meme-reactions')
        ->assertScript('localStorage.getItem("prism.meme-reactions")', 'true')
        ->navigate("/pull-requests/{$pullRequest->id}");
    // Pick the first GIF, then one of the shared phrases rather than a line written for that GIF: the first one.
    $page->script('() => { const values = [0, 0.9, 0]; let call = 0; Math.random = () => values[call++ % values.length]; }');

    clickOnce($page, 'internal:role=button[name="Approve"s]');
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->waitForText("LGTM: Let's Get This Merged.")
        ->assertSee('Approved by you')
        // It never gets in the way: clicks go through it, and it goes away on its own.
        ->assertScript('getComputedStyle(document.querySelector("[data-meme-reaction]")).pointerEvents', 'none')
        ->assertScript(elementDisappears('[data-meme-reaction]'), true)
        ->assertNoJavaScriptErrors();
});

it('reacts with a meme when Claude starts fixing the pull request', function () {
    Queue::fake([MakeCodeChanges::class]);
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::ALLOW_CODE_CHANGES, true);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $pullRequest->repository->update(['local_path' => sys_get_temp_dir()]);

    $page = clickOnce(visit('/settings/appearance'), '#meme-reactions')
        ->navigate("/pull-requests/{$pullRequest->id}");
    $page->script('() => { Math.random = () => 0; }');

    clickOnce($page, 'internal:role=button[name="Fix with Claude"s]')
        ->fill('#fix-instructions', 'Make the limit configurable.');
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->waitForText('Fine. Claude will do it itself.')
        ->assertNoJavaScriptErrors();

    Queue::assertPushed(MakeCodeChanges::class);
});

it('keeps the viewed progress in sight and moves on to the next file when you mark one viewed', function () {
    $files = array_map(fn (int $number): array => [
        'filename' => sprintf('src/File%02d.php', $number),
        'additions' => 20,
        'patch' => "@@ -0,0 +1,20 @@\n".implode("\n", array_map(fn (int $line): string => "+// line {$line}", range(1, 20))),
    ], range(1, 30));
    $this->github->withFiles('acme/api', 101, $files);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('src/File01.php')
        ->assertSee('0 of 30 files viewed');
    clickOnce($page, 'section[data-file-path="src/File01.php"] [role="checkbox"]')
        ->assertSee('1 of 30 files viewed');

    expect($page->script(fileIsJustBelowTheToolbar('src/File02.php')))->toBeTrue();

    clickOnce($page, 'section[data-file-path="src/File02.php"] [role="checkbox"]')
        ->assertSee('2 of 30 files viewed')
        ->assertNoJavaScriptErrors();

    expect($page->script(fileIsJustBelowTheToolbar('src/File03.php')))->toBeTrue();
});

it('says when every file has been viewed', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('app/Http/Middleware/RateLimit.php');
    clickOnce($page, 'section[data-file-path="app/Http/Middleware/RateLimit.php"] [role="checkbox"]')
        ->waitForText('File viewed')
        ->assertNoJavaScriptErrors();
});

it('keeps showing the changed files after syncing with GitHub', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('app/Http/Middleware/RateLimit.php');
    clickOnce($page, 'Sync with GitHub')
        ->waitForText('Syncing with GitHub…')
        ->waitForText('app/Http/Middleware/RateLimit.php')
        ->assertDontSee('Loading the changed files from GitHub…')
        ->assertNoJavaScriptErrors();
});

it('opens a file on GitHub from the desktop app without reloading the changed files', function () {
    config(['nativephp-internal.running' => true]);
    Shell::fake();
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('app/Http/Middleware/RateLimit.php');
    clickOnce($page, 'section[data-file-path="app/Http/Middleware/RateLimit.php"] header a[href$="/files"]');

    // The app serves one request at a time, so this request is answered after the one that opened the link.
    $page->script('function () { return fetch("/settings/about").then((response) => response.status); }');

    $page->assertSee('app/Http/Middleware/RateLimit.php')
        ->assertDontSee('Loading the changed files from GitHub…')
        ->assertNoJavaScriptErrors();
    Shell::assertOpenedExternal('https://github.com/acme/api/pull/101/files');
});

it('snoozes the pull request from its page', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}");
    clickOnce($page, 'internal:role=button[name="Snooze"s]');
    clickOnce($page, 'internal:role=menuitem[name="For 3 days"i]')
        ->waitForText('Snoozed for 3 days.')
        ->assertSee('Snoozed until')
        ->assertNoJavaScriptErrors();

    expect($pullRequest->fresh()->isSnoozed())->toBeTrue();
});

it('shows AI findings under the lines they are about and triages them there', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $finding = ReviewFinding::factory()->create([
        'review_run_id' => ReviewRun::factory()->create(['pull_request_id' => $pullRequest->id])->id,
        'severity' => FindingSeverity::High,
        'title' => 'Limit is applied before authentication',
        'path' => 'app/Http/Middleware/RateLimit.php',
        'line' => 2,
    ]);
    $file = 'section[data-file-path="app/Http/Middleware/RateLimit.php"]';

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests')
        ->assertSeeIn($file, 'Limit is applied before authentication');

    trackRequests($page);
    clickOnce($page, "[data-finding-id=\"{$finding->id}\"] button[aria-label=\"Mark read\"]");
    waitForRequests($page);

    $page->assertNoJavaScriptErrors();
    expect($finding->fresh()->status)->toBe(FindingStatus::Read);
});

/*
 * Guards trackRequests() and waitForRequests() in tests/Pest.php. This page loads its files, conversation and details
 * with requests of its own, and one of them can end after a test has begun counting.
 */
it('waits for the request a click sends when one the page made earlier ends after the count began', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $finding = ReviewFinding::factory()->create([
        'review_run_id' => ReviewRun::factory()->create(['pull_request_id' => $pullRequest->id])->id,
        'path' => 'app/Http/Middleware/RateLimit.php',
        'line' => 2,
    ]);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');

    trackRequests($page);
    // What Inertia announces when a visit ends, here for one that began before the count did.
    $page->script('function () { document.dispatchEvent(new CustomEvent("inertia:finish", { detail: { visit: {} } })); }');
    clickOnce($page, "[data-finding-id=\"{$finding->id}\"] button[aria-label=\"Mark read\"]");
    waitForRequests($page);

    $page->assertNoJavaScriptErrors();
    expect($finding->fresh()->status)->toBe(FindingStatus::Read);
});

it('keeps a small badge the height of the line of small text it sits in', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewFinding::factory()->create([
        'review_run_id' => ReviewRun::factory()->create(['pull_request_id' => $pullRequest->id])->id,
        'title' => 'Limit is applied before authentication',
    ]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Limit is applied before authentication')
        ->assertScript(<<<'JS'
            function () {
                const badge = [...document.querySelectorAll('[data-finding-row] span')].find((span) => span.textContent.trim() === 'Unread');

                // A 16px line and a 1px border above and below, whatever the badge's own font size.
                return Math.round(badge.getBoundingClientRect().height * 100) / 100;
            }
            JS, 18)
        ->assertNoJavaScriptErrors();
});

it('counts a finding you dismissed as no longer open, and keeps it in sight under the open ones', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $run = ReviewRun::factory()->for($pullRequest)->create(['head_sha' => 'headsha']);
    ReviewFinding::factory()->for($run)->create(['title' => 'Window is never reset', 'severity' => FindingSeverity::Medium, 'status' => FindingStatus::Read]);
    ReviewFinding::factory()->for($run)->create(['title' => 'Header name is hard-coded', 'severity' => FindingSeverity::Critical, 'status' => FindingStatus::NotBlocker]);
    $unread = ReviewFinding::factory()->for($run)->create(['title' => 'Limit is applied before authentication', 'severity' => FindingSeverity::High]);
    $titles = '[...document.querySelectorAll("[data-finding-row] [data-finding-title]")].map((title) => title.textContent.trim())';
    $chips = fn (string $kind): string => "[...document.querySelectorAll('[data-{$kind}-filter]')].map((chip) => chip.textContent.replace(/\\s+/g, ' ').trim())";

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Limit is applied before authentication')
        ->assertSeeIn('internal:role=tab[name="AI findings"i]', '(2 open)')
        ->assertScript($chips('status'), ['Open 2', 'Unread 1', 'Read 1', 'Not a blocker 1'])
        ->assertScript($chips('severity'), ['High 1', 'Medium 1'])
        ->assertScript($titles, ['Limit is applied before authentication', 'Window is never reset', 'Header name is hard-coded'])
        ->assertSeeIn('[data-dismissed-findings]', 'Dismissed 1');

    trackRequests($page);
    clickOnce($page, '[data-finding-row]:has-text("Limit is applied before authentication") button[title^="Not useful"]');
    waitForRequests($page);

    $page->assertSeeIn('internal:role=tab[name="AI findings"i]', '(1 open)')
        ->assertSeeIn('[data-dismissed-findings]', 'Dismissed 2')
        ->assertScript($chips('status'), ['Open 1', 'Read 1', 'Not useful 1', 'Not a blocker 1'])
        ->assertNotPresent('[data-severity-filter]')
        ->assertScript($titles, ['Window is never reset', 'Header name is hard-coded', 'Limit is applied before authentication']);
    expect($unread->fresh()->status)->toBe(FindingStatus::NotUseful);

    clickOnce($page, '[data-status-filter="not_blocker"]')
        ->assertScript($titles, ['Header name is hard-coded'])
        ->assertNotPresent('[data-dismissed-findings]')
        ->assertNoJavaScriptErrors();
});

it('says so when every finding is dismissed, and still lists them', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewFinding::factory()->for(ReviewRun::factory()->for($pullRequest)->create())->create([
        'title' => 'Header name is hard-coded',
        'status' => FindingStatus::NotUseful,
    ]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('internal:role=tab[name="AI findings"i]', '(0 open)')
        ->assertSee('No open findings')
        ->assertSee('Everything Claude found has been resolved or dismissed.')
        ->assertSeeIn('[data-dismissed-findings]', 'Dismissed 1')
        ->assertSee('Header name is hard-coded')
        ->assertNoJavaScriptErrors();
});

it('shows code in a finding title as code, never as HTML, and keeps the file name when the path is long', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewFinding::factory()->for(ReviewRun::factory()->for($pullRequest)->create())->create([
        'title' => 'Escape `<b>client</b>` before `RateLimit::handle()` logs it',
        'path' => 'app/Http/Middleware/RateLimit.php',
        'line' => 12,
    ]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('before')
        ->assertScript('[...document.querySelectorAll("[data-finding-row] [data-finding-title] code")].map((code) => code.textContent)', ['<b>client</b>', 'RateLimit::handle()'])
        ->assertScript('document.querySelector("[data-finding-row] [data-finding-title]").textContent.trim()', 'Escape <b>client</b> before RateLimit::handle() logs it')
        ->assertNotPresent('[data-finding-row] b')
        // The folders are cut short on their own, so the file name and the line stay.
        ->assertScript('[...document.querySelectorAll("[data-finding-row] [data-finding-location] span:not(:has(span))")].map((part) => part.textContent)', ['app/Http/Middleware/', 'RateLimit.php', ':12'])
        ->assertAttribute('[data-finding-row] [data-finding-location]', 'title', 'app/Http/Middleware/RateLimit.php:12')
        ->assertNoJavaScriptErrors();
});

/*
 * Names from GitHub and Claude can be longer than a dialog, a card or the window is wide, with nowhere to break. The
 * tests below open the smallest window and check that such names wrap or are cut short where they are shown.
 */
it('keeps a long file path, name and branch inside the dialog', function (Closure $open) {
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $settings->set(AppSettings::ALLOW_CODE_CHANGES, true);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = pullRequestWithLongNames($this->github);
    $pullRequest->repository->update(['local_path' => sys_get_temp_dir()]);
    $page = visit("/pull-requests/{$pullRequest->id}")->resize(960, 640);

    $open($page);

    $page->assertScript(overflowingSideways('[role="dialog"]'), [])
        ->assertNoJavaScriptErrors();
})->with([
    'that posts a finding' => [fn ($page) => clickOnce($page, '[data-finding-row] button[title="Post to pull request (p)"]')
        ->assertSeeIn('[role="dialog"]', 'Post finding to the pull request')],
    'that submits your review' => [fn ($page) => clickOnce($page, 'internal:role=button[name="Finish your review"i]')
        ->assertSeeIn('[role="dialog"]', 'Attach AI findings')],
    'that starts a fix with Claude' => [fn ($page) => clickOnce($page, 'internal:role=button[name="Fix with Claude"s]')
        ->assertSeeIn('[role="dialog"]', 'hubot:')],
]);

it('wraps a long title and long names in findings, so the pull request never scrolls sideways', function () {
    $pullRequest = pullRequestWithLongNames($this->github);

    visit("/pull-requests/{$pullRequest->id}")
        ->resize(960, 640)
        ->assertSeeIn('[data-finding-row]', 'never reaches')
        ->assertScript('document.documentElement.scrollWidth <= document.documentElement.clientWidth')
        // The row of tabs is the one thing here that scrolls sideways when the window is narrow.
        ->assertScript(overflowingSideways('main', [':has(> [role="tablist"])']), [])
        ->assertNoJavaScriptErrors();
});

it('cuts a long file name short in the header of a changed file, clear of the buttons beside it', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $path = 'app/Http/Middleware/RateLimitExceededResponseFactoryWithRetryAfterHeaderAndProblemDetailsBodyForJsonAndHtmlClients.php';
    $this->github->withFiles('acme/api', 101, [['filename' => $path, 'status' => 'added', 'patch' => "@@ -0,0 +1 @@\n+<?php // respond"]]);

    visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->resize(960, 640)
        ->waitForText('// respond')
        ->assertScript(overflowingSideways("section[data-file-path=\"{$path}\"] header"), [])
        ->assertAttribute("section[data-file-path=\"{$path}\"] header button[aria-expanded]", 'title', $path)
        ->assertNoJavaScriptErrors();
});

it('keeps a long branch name inside the card of a change Claude made', function () {
    $pullRequest = pullRequestWithLongNames($this->github);
    CodeChange::factory()->for($pullRequest)->create();

    visit("/pull-requests/{$pullRequest->id}?tab=changes")
        ->resize(960, 640)
        ->waitForText('commits on')
        ->assertScript(overflowingSideways('article', ['.diff-table']), [])
        ->assertNoJavaScriptErrors();
});

it('says a review is out of date before its summary, and runs it again from there', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['head_sha' => 'oldsha', 'summary' => 'The limit works for signed-in clients.']);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('[data-review-out-of-date]', 'New commits were pushed after this review. Re-run it to check them.')
        ->assertScript(<<<'JS'
            function () {
                const notice = document.querySelector('[data-review-out-of-date]');
                const summary = [...document.querySelectorAll('p')].find((paragraph) => paragraph.textContent.includes('The limit works for signed-in clients.'));

                return Boolean(notice.compareDocumentPosition(summary) & Node.DOCUMENT_POSITION_FOLLOWING);
            }
            JS, true)
        ->assertAttributeContains('header [data-run-review]', 'class', 'bg-primary');

    clickOnce($page, '[data-review-out-of-date] [data-run-review]')
        ->assertSee('Re-run the AI review?')
        ->assertNoJavaScriptErrors();
});

it('leaves re-running a review that is up to date as a quiet button', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['head_sha' => 'headsha', 'summary' => 'The limit works for signed-in clients.']);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('The limit works for signed-in clients.')
        ->assertNotPresent('[data-review-out-of-date]')
        ->assertSeeIn('header [data-run-review]', 'Re-run AI review')
        ->assertAttributeDoesntContain('header [data-run-review]', 'class', 'bg-primary')
        ->assertNoJavaScriptErrors();
});

it('starts a review with the effort and ultracode you pick, and from your usual effort the next time', function () {
    Queue::fake([RunPullRequestReview::class]);
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::CLAUDE_EFFORT, 'high');
    app(AppSettings::class)->set(AppSettings::CLAUDE_MAX_BUDGET_USD, 5);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $page = visit("/pull-requests/{$pullRequest->id}");

    clickOnce($page, 'header [data-run-review]')
        ->assertSelected('[role="dialog"] select', 'high')
        ->assertAttribute('[role="dialog"] [role="switch"]', 'aria-checked', 'false')
        ->assertDontSee('your maximum in Settings → Claude');
    // Down to the smallest window the app allows, starting the review doesn't take any scrolling.
    $page->resize(960, 640)
        ->assertScript('document.querySelector("[role=dialog]").getBoundingClientRect().bottom <= window.innerHeight')
        ->assertScript('(({ scrollHeight, clientHeight }) => scrollHeight <= clientHeight)(document.querySelector("[role=dialog]"))');
    $page->select('[role="dialog"] select', 'xhigh');
    clickOnce($page, '[role="dialog"] [role="switch"]')
        ->assertSee('Claude stops without any findings once a review has cost $5.00, your maximum in Settings → Claude.');

    // Closed without starting anything: the costly choice isn't still on the next time.
    clickOnce($page, 'internal:role=button[name="Cancel"s]')
        ->assertMissing('[role="dialog"]');
    clickOnce($page, 'header [data-run-review]')
        ->assertSelected('[role="dialog"] select', 'high')
        ->assertAttribute('[role="dialog"] [role="switch"]', 'aria-checked', 'false');

    $page->select('[role="dialog"] select', 'xhigh');
    clickOnce($page, '[role="dialog"] [role="switch"]')
        ->assertAttribute('[role="dialog"] [role="switch"]', 'aria-checked', 'true');
    trackRequests($page);
    clickOnce($page, 'internal:role=button[name="Start review"s]');
    waitForRequests($page);
    $page->assertMissing('[role="dialog"]')
        ->assertNoJavaScriptErrors();

    expect($pullRequest->reviewRuns()->sole())
        ->effort->toBe(ClaudeEffort::ExtraHigh)
        ->ultracode->toBeTrue();
});

it('says what a review ran with, and runs a failed one again just as it was', function () {
    Queue::fake([RunPullRequestReview::class]);
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->count(3)->for($pullRequest)->create(['head_sha' => 'headsha', 'model' => 'opus', 'effort' => 'medium', 'duration_ms' => 60_000]);
    ReviewRun::factory()->for($pullRequest)->create([
        'status' => AiTaskStatus::Failed, 'error' => 'Claude Code did not finish within 55 minutes.', 'summary' => null, 'verdict' => null, 'effort' => 'xhigh', 'ultracode' => true,
    ]);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('section [data-review-setup]', 'opus · medium effort');
    trackRequests($page);
    clickOnce($page, 'internal:role=button[name="Try again with ultracode"s]');
    waitForRequests($page);

    $again = $pullRequest->reviewRuns()->latest('id')->first();
    expect($again)
        ->status->toBe(AiTaskStatus::Queued)
        ->effort->toBe(ClaudeEffort::ExtraHigh)
        ->ultracode->toBeTrue();

    // How long the other reviews took says nothing about this one.
    $again->update(['status' => AiTaskStatus::Running, 'started_at' => now()]);
    $page->navigate("/pull-requests/{$pullRequest->id}?tab=history")
        ->assertSeeIn('li:has-text("Failed") [data-review-setup]', 'xhigh effort · ultracode')
        ->navigate("/pull-requests/{$pullRequest->id}?tab=findings")
        ->assertSee('Claude is reviewing with ultracode…')
        ->assertNotPresent('[data-typical-duration]')
        ->assertNoJavaScriptErrors();
});

it('cancels an AI review that is still running', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $run = ReviewRun::factory()->running()->for($pullRequest)->create();

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Claude is reviewing…');
    clickOnce($page, 'internal:role=button[name="Cancel review"s]')
        ->waitForText('AI review cancelled')
        ->assertDontSee('Claude is reviewing…')
        ->assertDontSee('Claude found nothing to flag')
        ->assertNoJavaScriptErrors();

    expect($run->fresh()->status)->toBe(AiTaskStatus::Cancelled);
});

it('highlights the words that changed within an edited line', function () {
    $this->github->withFiles('acme/api', 101, [
        ['filename' => 'config/limits.php', 'additions' => 1, 'deletions' => 1, 'patch' => "@@ -1 +1 @@\n-    'per_minute' => 30,\n+    'per_minute' => 60,"],
    ]);
    $pullRequest = PullRequest::firstWhere('number', 101);

    visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('config/limits.php')
        ->assertSeeIn('.diff-row-del mark.diff-word', '30')
        ->assertSeeIn('.diff-row-add mark.diff-word', '60')
        ->assertNoJavaScriptErrors();
});

it('colours the code by its language', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests')
        ->assertScript(elementAppears('section[data-file-path="app/Http/Middleware/RateLimit.php"] .diff-token'), true)
        ->assertNoJavaScriptErrors();
});

it('shows the diff side by side and remembers the choice', function () {
    withConfigFileChangedInTwoPlaces($this->github);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('config/limits.php');
    clickOnce($page, 'button[title="Side by side"]')
        ->assertPresent('[data-path="config/limits.php"][data-side="LEFT"][data-line="2"]')
        ->assertPresent('[data-path="config/limits.php"][data-side="RIGHT"][data-line="2"]')
        ->assertScript('localStorage.getItem("prism.diff-layout")', 'split')
        ->assertNoJavaScriptErrors();
});

it('shows the unchanged lines between the changes', function () {
    withConfigFileChangedInTwoPlaces($this->github);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('config/limits.php')
        ->assertDontSee('line 6');
    clickOnce($page, 'internal:role=button[name="Show 5 hidden lines"i]')
        ->waitForText('line 6')
        ->assertSee('line 4')
        ->assertSee('line 8')
        ->assertNoJavaScriptErrors();
});

it('selects lines with the keyboard', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests')
        ->keys('section[data-file-path="app/Http/Middleware/RateLimit.php"] .diff-table', ['ArrowDown', 'Shift+ArrowDown'])
        ->assertSee('lines 1–2 selected')
        ->assertNoJavaScriptErrors();
});

it('adds comments to your review and posts them when you submit it', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Say which requests this limits.');
    clickOnce($page, 'internal:role=button[name="Add to review"i]')
        ->waitForText('Added to your review.')
        ->assertSee('1 comment waiting in your review')
        ->assertSeeIn('[data-pending-comment-id]', 'Say which requests this limits.');

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments'))->toBe([]);

    clickOnce($page, 'internal:role=button[name="Finish your review"i]')
        ->assertSee('Your comments')
        ->assertSeeIn('[role="dialog"] button[type="submit"]', 'Comment');
    clickOnce($page, 'internal:role=radio[name="Approve"i]');
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->waitForText('Approved by you')
        ->assertDontSee('waiting in your review')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/reviews')[0]['comments'])->toBe([[
        'side' => 'RIGHT',
        'path' => 'app/Http/Middleware/RateLimit.php',
        'line' => 2,
        'body' => 'Say which requests this limits.',
    ]])
        ->and(PendingReviewComment::count())->toBe(0);
});

it('starts a suggested change from the selected lines', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]');
    clickOnce($page, 'internal:role=button[name="Suggest a change"i]')
        ->assertValue('textarea[aria-label="Comment"]', "```suggestion\n// limit requests\n```\n")
        ->assertNoJavaScriptErrors();
});

it('marks the file at the top viewed with v', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');

    trackRequests($page);
    $page->keys('#app', 'v');
    waitForRequests($page);

    $page->assertSee('File viewed')->assertNoJavaScriptErrors();
    expect(PullRequestFileView::where('path', 'app/Http/Middleware/RateLimit.php')->exists())->toBeTrue();
});

it('renders Markdown from Claude that is crafted to be slow without freezing the page', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->create([
        'pull_request_id' => $pullRequest->id,
        'summary' => implode("\n\n", [
            '# Slow heading'.str_repeat(' ', 3000).'x',
            str_repeat('>', 5000).' deeply quoted',
            str_repeat('[', 5000),
            'The rest of the summary still shows.',
        ]),
    ]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('The rest of the summary still shows.')
        ->assertSee('deeply quoted')
        ->assertNoJavaScriptErrors();
});

it('says where a queued AI review is in line and how long reviews usually take', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $other = PullRequest::factory()->for($pullRequest->repository)->create();
    app(AppSettings::class)->set(AppSettings::REVIEW_RUNNERS, 1);
    ReviewRun::factory()->count(3)->for($other)->create(['duration_ms' => 180_000]);
    CodeQuestion::factory()->running()->for($other)->create();
    ReviewRun::factory()->queued()->for($pullRequest)->create();

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('[data-queue-position]', 'Queued — next in line')
        ->assertSee('1 of 1 runner busy')
        ->assertSeeIn('[data-typical-duration]', 'Reviews of this repository usually take about 3m.')
        ->assertNoJavaScriptErrors();
});

it('says when a running AI review is taking longer than reviews usually do', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->count(3)->for(PullRequest::factory()->for($pullRequest->repository)->create())->create(['duration_ms' => 180_000]);
    ReviewRun::factory()->running()->for($pullRequest)->create(['started_at' => now()->subMinutes(5)]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Claude is reviewing…')
        ->assertSeeIn('[data-typical-duration]', 'This one is taking longer than usual. Reviews of this repository usually take about 3m.')
        ->assertNoJavaScriptErrors();
});

it('charts how the findings changed from one AI review to the next', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['new_findings_count' => 4, 'finished_at' => now()->subDay()]);
    ReviewRun::factory()->for($pullRequest)->create(['new_findings_count' => 1, 'repeated_findings_count' => 2, 'resolved_findings_count' => 2]);

    visit("/pull-requests/{$pullRequest->id}?tab=history")
        ->assertSee('Findings after each review')
        ->assertCount('[data-review-trend-column]', 2)
        ->assertSeeIn('[data-review-trend-readout]', 'Latest review: 1 new, 2 still present, 2 resolved')
        ->keys('[data-review-trend] [role="group"]', 'ArrowLeft')
        ->assertSeeIn('[data-review-trend-readout]', '4 new, 0 still present, 0 resolved')
        ->assertNoJavaScriptErrors();
});

it('leaves the findings chart out until there are two AI reviews to compare', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['new_findings_count' => 4]);

    visit("/pull-requests/{$pullRequest->id}?tab=history")
        ->assertSee('Prompt used')
        ->assertMissing('[data-review-trend]')
        ->assertNoJavaScriptErrors();
});

it('leaves findings you dismissed out of the diff and out of the review you submit', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $run = ReviewRun::factory()->for($pullRequest)->create();
    $onLine = ['path' => 'app/Http/Middleware/RateLimit.php', 'line' => 2];
    ReviewFinding::factory()->for($run)->create(['title' => 'Window is never reset', ...$onLine]);
    ReviewFinding::factory()->for($run)->create(['title' => 'Header name is hard-coded', 'status' => FindingStatus::NotBlocker, ...$onLine]);
    ReviewFinding::factory()->for($run)->create(['title' => 'Rename the class', 'status' => FindingStatus::NotUseful, ...$onLine]);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests')
        ->assertSeeIn('[data-file-path="app/Http/Middleware/RateLimit.php"]', 'Window is never reset')
        ->assertDontSeeIn('[data-file-path="app/Http/Middleware/RateLimit.php"]', 'Header name is hard-coded');
    clickOnce($page, 'internal:role=button[name="Comment"s]')
        ->assertSeeIn('[role="dialog"]', 'Window is never reset')
        ->assertDontSeeIn('[role="dialog"]', 'Header name is hard-coded')
        ->assertDontSeeIn('[role="dialog"]', 'Rename the class')
        ->assertNoJavaScriptErrors();
});

it('keeps the pull request in sight in one line once its header has scrolled away', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $this->github->withFiles('acme/api', 101, [['filename' => 'long.txt', 'patch' => "@@ -0,0 +1,120 @@\n".implode("\n", array_map(fn (int $line): string => "+line {$line}", range(1, 120)))]]);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->resize(960, 640)
        ->waitForText('line 60')
        ->assertNotPresent('[data-pull-request-bar]');
    $page->script('window.scrollTo(0, 1200)');
    $page->assertSeeIn('[data-pull-request-bar]', 'Add rate limiting')
        ->assertScript(overflowingSideways('[data-pull-request-bar]'), []);
    clickOnce($page, '[data-pull-request-bar] button:has-text("Review")')
        ->assertPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();
});

it('stops Claude while it is changing the code', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $change = CodeChange::factory()->running()->for($pullRequest)->create();

    $page = visit("/pull-requests/{$pullRequest->id}?tab=changes");
    clickOnce($page, 'internal:role=button[name="Stop Claude"i]')
        ->waitForText('You stopped Claude before it finished.')
        ->assertNotPresent('internal:role=button[name="Stop Claude"i]')
        ->assertNoJavaScriptErrors();

    expect($change->fresh()->status)->toBe(CodeChangeStatus::Cancelled);
});

it('says when Claude reviewed without the linked checkout', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['checkout_failed' => true]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSeeIn('[data-checkout-failed]', 'Claude worked from the diff alone')
        ->assertNoJavaScriptErrors();
});

it('scrolls the row of tabs to the one that is open', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $isInSight = <<<'JS'
        () => {
            const tab = document.querySelector('[role="tab"][data-state="active"]');
            const box = tab.getBoundingClientRect();
            const row = tab.closest('.overflow-x-auto').getBoundingClientRect();

            return box.left >= row.left && box.right <= row.right;
        }
        JS;

    $page = visit("/pull-requests/{$pullRequest->id}?tab=history")
        ->resize(960, 640)
        ->assertScript($isInSight);
    $page->navigate("/pull-requests/{$pullRequest->id}?tab=history")
        ->assertSee('Review history')
        ->assertScript($isInSight)
        ->assertNoJavaScriptErrors();
});

it('keeps the actions of a pull request on one row in the smallest window', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create();

    visit("/pull-requests/{$pullRequest->id}")
        ->resize(960, 640)
        ->assertSeeIn('[data-pull-request-actions]', 'Fix with Claude')
        ->assertScript('new Set([...document.querySelectorAll("[data-pull-request-actions] button")].map((button) => Math.round(button.getBoundingClientRect().top))).size', 1)
        ->assertNoJavaScriptErrors();
});

it('keeps the submit button in sight in a review dialog that is taller than the window', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewFinding::factory()->count(8)->for(ReviewRun::factory()->for($pullRequest))->create(['pull_request_id' => $pullRequest->id]);

    $page = visit("/pull-requests/{$pullRequest->id}")->resize(960, 640);
    clickOnce($page, 'internal:role=button[name="Comment"s]')
        ->assertSee('Attach AI findings')
        ->assertScript(<<<'JS'
            () => {
                const dialog = document.querySelector('[role="dialog"]');
                const submit = dialog.querySelector('button[type="submit"]').getBoundingClientRect();

                const bottom = dialog.getBoundingClientRect().bottom;
                const footer = dialog.querySelector('button[type="submit"]').parentElement.getBoundingClientRect();

                // Nothing may show under the buttons either.
                return dialog.scrollHeight > dialog.clientHeight && submit.bottom <= bottom && Math.abs(footer.bottom - bottom) <= 2;
            }
            JS)
        ->assertNoJavaScriptErrors();
});

it('highlights the open pull request once in the sidebar', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $pullRequest->update(['review_requested_at' => now()]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertPresent("[data-recently-added-pull-requests] [data-sidebar-pull-request=\"{$pullRequest->id}\"]")
        ->assertPresent("[data-recent-pull-requests] [data-sidebar-pull-request=\"{$pullRequest->id}\"]")
        ->assertCount('[data-sidebar-pull-request] [data-active="true"]', 1)
        ->assertNoJavaScriptErrors();
});

it('sums up a closed review thread and a closed question, and shows an open question once', function () {
    $this->github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(101, 'Add rate limiting', [
            'reviewThreads' => ['nodes' => [[
                'id' => 'PRRT_1',
                'isResolved' => true,
                'isOutdated' => false,
                'path' => 'config/limits.php',
                'diffSide' => 'RIGHT',
                'line' => 2,
                'originalLine' => 2,
                'comments' => ['nodes' => [[...FakeGithub::comment('hubot', 'Is this enough?'), 'diffHunk' => '']]],
            ]]],
        ]),
    ]);
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 101);
    CodeQuestion::factory()->for($pullRequest)->create(['prompt' => 'Why sixty?', 'start_line' => 5, 'end_line' => 7]);
    $timesAsked = 'document.querySelector("main").innerText.split("Why sixty?").length - 1';

    $page = visit("/pull-requests/{$pullRequest->id}?tab=conversation")
        ->waitForText('Is this enough?')
        ->assertScript('document.querySelector("main").innerText.includes("hubot Is this enough?")', true)
        ->navigate("/pull-requests/{$pullRequest->id}?tab=questions")
        ->waitForText('Why sixty?')
        ->assertScript($timesAsked, 1);
    clickOnce($page, 'button:has-text("Lines 5")')
        ->assertScript($timesAsked, 1)
        ->assertNoJavaScriptErrors();
});

it('keeps a half-written comment while a sync brings in new commits, and posts it on the commit on screen', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $limiter = ['filename' => 'app/Http/Middleware/RateLimit.php', 'status' => 'added', 'additions' => 2, 'patch' => "@@ -0,0 +1,2 @@\n+<?php\n+// limit requests"];

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which');

    $this->github
        ->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', [
            ...FakeGithub::requestedFrom('octocat'), 'headRefOid' => 'newhead', 'updatedAt' => '2026-10-03T10:00:00Z',
        ])])
        ->withFiles('acme/api', 101, [$limiter, ['filename' => 'config/limits.php', 'patch' => "@@ -1 +1,2 @@\n <?php\n+// sixty a minute"]]);
    clickOnce($page, 'internal:role=button[name="Sync with GitHub"i]')
        ->waitForText('// sixty a minute')
        ->assertValue('textarea[aria-label="Comment"]', 'Limits which')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, 'section[data-file-path="app/Http/Middleware/RateLimit.php"] button[type="submit"]')
        ->waitForText('Comment added.')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments')[0])
        ->body->toBe('Limits which requests?')
        ->commit_id->toBe('newhead');
});

it('asks you to choose the lines again when new commits changed the file you were commenting on, and keeps your words', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $line = '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]';

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests');
    clickOnce($page, $line);
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');

    $this->github
        ->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', [
            ...FakeGithub::requestedFrom('octocat'), 'headRefOid' => 'newhead', 'updatedAt' => '2026-10-03T10:00:00Z',
        ])])
        ->withFiles('acme/api', 101, [[
            'filename' => 'app/Http/Middleware/RateLimit.php', 'status' => 'added', 'sha' => 'newblob', 'patch' => "@@ -0,0 +1,2 @@\n+<?php\n+// limit logins",
        ]]);
    clickOnce($page, 'internal:role=button[name="Sync with GitHub"i]')
        ->waitForText('Select the lines again to carry on: what you wrote is kept.')
        ->assertSee('// limit logins')
        ->assertNotPresent('textarea[aria-label="Comment"]');
    clickOnce($page, $line)
        ->assertDontSee('Select the lines again to carry on');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->assertValue('textarea[aria-label="Comment"]', 'Limits which requests?')
        ->assertNoJavaScriptErrors();
});

it('marks the next file viewed with v after moving to it with j', function () {
    $long = "@@ -0,0 +1,60 @@\n".implode("\n", array_map(fn (int $line): string => "+line {$line}", range(1, 60)));
    $this->github->withFiles('acme/api', 101, [
        ['filename' => 'a.txt', 'status' => 'added', 'patch' => $long],
        ['filename' => 'b.txt', 'status' => 'added', 'patch' => $long],
        ['filename' => 'c.txt', 'status' => 'added', 'patch' => $long],
    ]);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('a.txt');
    $page->keys('#app', 'j');
    $page->assertScript(fileIsJustBelowTheToolbar('a.txt'), true);
    $page->keys('#app', 'j');
    $page->assertScript(fileIsJustBelowTheToolbar('b.txt'), true);

    trackRequests($page);
    $page->keys('#app', 'v');
    waitForRequests($page);

    $page->assertScript(fileIsJustBelowTheToolbar('c.txt'), true)
        ->assertNoJavaScriptErrors();
    expect(PullRequestFileView::pluck('path')->all())->toBe(['b.txt']);
});

it('says when a comment in your review was written on an earlier commit', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    PendingReviewComment::factory()->for($pullRequest)->create(['path' => 'app/Http/Middleware/RateLimit.php', 'line' => 2, 'head_sha' => 'olderhead']);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// limit requests')
        ->assertSeeIn('[data-pending-comment-id]', 'written on an earlier commit');
    clickOnce($page, 'internal:role=button[name="Finish your review"i]')
        ->assertSeeIn('[role="dialog"]', 'written on an earlier commit')
        ->assertNoJavaScriptErrors();
});

it('keeps a half-written follow-up question while you look something up in another tab', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    CodeQuestion::factory()->for($pullRequest)->create(['prompt' => 'Why sixty?', 'start_line' => 5, 'end_line' => 7]);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=questions");
    clickOnce($page, 'button:has-text("Lines 5")');
    clickOnce($page, 'internal:role=button[name="Ask a follow-up…"i]')
        ->fill('textarea[aria-label="Question for Claude"]', 'And per')
        ->click('internal:role=tab[name="Description"i]')
        ->assertSee('Limits each client to 60 requests a minute.')
        ->click('internal:role=tab[name="Questions"i]')
        ->assertValue('textarea[aria-label="Question for Claude"]', 'And per')
        ->assertNoJavaScriptErrors();
});

it('leaves a follow-up question you cancelled closed, and keeps its text for when you open it again', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    CodeQuestion::factory()->for($pullRequest)->create(['prompt' => 'Why sixty?', 'start_line' => 5, 'end_line' => 7]);
    $followUp = 'internal:role=button[name="Ask a follow-up…"i]';

    $page = visit("/pull-requests/{$pullRequest->id}?tab=questions");
    clickOnce($page, 'button:has-text("Lines 5")');
    clickOnce($page, $followUp)
        ->fill('textarea[aria-label="Question for Claude"]', 'And per');
    clickOnce($page, 'internal:role=button[name="Cancel"s]')
        ->assertNotPresent('textarea[aria-label="Question for Claude"]');
    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->waitForText('Manage repositories')
        ->back()
        ->waitForText('Why sixty?')
        ->assertNotPresent('textarea[aria-label="Question for Claude"]');
    clickOnce($page, 'button:has-text("Lines 5")');
    clickOnce($page, $followUp)
        ->assertValue('textarea[aria-label="Question for Claude"]', 'And per')
        ->assertNoJavaScriptErrors();
});

it('offers one way to try again when the only AI review failed', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['status' => AiTaskStatus::Failed, 'error' => 'Claude ran out of time.']);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('The AI review failed')
        ->assertSee('Claude ran out of time.')
        ->assertVisible('internal:role=button[name="Try again"s]')
        ->assertDontSee('No AI review yet')
        ->assertNoJavaScriptErrors();
});

it('chooses the same review comments again when you retry a change that failed', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::ALLOW_CODE_CHANGES, true);
    $this->github->withPullRequests('acme/api', [
        FakeGithub::pullRequest(101, 'Add rate limiting', [
            'reviewThreads' => ['nodes' => [FakeGithub::reviewThread('config/limits.php', 2, FakeGithub::comment('hubot', 'Make this configurable.'))]],
        ]),
    ]);
    syncFromGithub();
    $pullRequest = PullRequest::firstWhere('number', 101);
    $pullRequest->repository->update(['local_path' => sys_get_temp_dir()]);
    CodeChange::factory()->for($pullRequest)->create([
        'status' => CodeChangeStatus::Failed,
        'instructions' => null,
        'finding_ids' => null,
        'comments' => [['author' => 'hubot', 'body' => 'Make this configurable.', 'path' => 'config/limits.php', 'line' => 2]],
    ]);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=changes")
        ->assertScript(elementAppears('[role="tab"] [title="1 unresolved thread"]'), true);
    clickOnce($page, 'internal:role=button[name="Try again"i]')
        ->assertSeeIn('[role="dialog"]', 'Make this configurable.')
        ->assertPresent('[role="dialog"] [role="checkbox"][data-state="checked"]')
        ->assertNoJavaScriptErrors();
});

it('keeps an address with underscores whole in a link Claude writes', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['summary' => 'See **[the package](https://example.com/src/__init__.py)** and __this__.']);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('the package')
        ->assertScript('[...document.querySelectorAll("strong a")].map((link) => link.getAttribute("href"))', ['https://example.com/src/__init__.py'])
        ->assertNoJavaScriptErrors();
});

it('keeps what you write about the next line while your last comment is still being posted', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $file = 'section[data-file-path="app/Http/Middleware/RateLimit.php"]';

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    holdChanges($page);
    clickOnce($page, "{$file} [data-line=\"2\"] [data-gutter]");
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, "{$file} button[type=\"submit\"]");
    clickOnce($page, "{$file} [data-line=\"1\"] [data-gutter]")
        ->assertValue('textarea[aria-label="Comment"]', '')
        ->fill('textarea[aria-label="Comment"]', 'Declare strict types.');

    releaseChanges($page)
        ->waitForText('Comment added.')
        ->waitForText('Limits which requests?')
        ->assertValue('textarea[aria-label="Comment"]', 'Declare strict types.')
        ->assertNoJavaScriptErrors();
    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments'))->toHaveCount(1)
        ->and($this->github->sent('POST', '/repos/acme/api/pulls/101/comments')[0]['line'])->toBe(2);
});

it('puts a comment back on its line when GitHub refused it after you moved on', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $file = 'section[data-file-path="app/Http/Middleware/RateLimit.php"]';
    $this->github->refuseNext('/pulls/101/comments', 502);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    holdChanges($page);
    clickOnce($page, "{$file} [data-line=\"2\"] [data-gutter]");
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, "{$file} button[type=\"submit\"]");
    clickOnce($page, "{$file} [data-line=\"1\"] [data-gutter]")
        ->assertValue('textarea[aria-label="Comment"]', '');

    releaseChanges($page)
        ->waitForText('GitHub returned 502')
        ->assertValue('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, "{$file} button[type=\"submit\"]")
        ->waitForText('Comment added.')
        ->assertNotPresent('textarea[aria-label="Comment"]')
        ->assertNoJavaScriptErrors();
    expect(array_column($this->github->sent('POST', '/repos/acme/api/pulls/101/comments'), 'line'))->toBe([2, 2]);
});

it('leaves you typing where you are when GitHub refuses a comment you sent earlier', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $file = 'section[data-file-path="app/Http/Middleware/RateLimit.php"]';
    $this->github->refuseNext('/pulls/101/comments', 502);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    holdChanges($page);
    clickOnce($page, "{$file} [data-line=\"2\"] [data-gutter]");
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, "{$file} button[type=\"submit\"]");
    clickOnce($page, "{$file} [data-line=\"1\"] [data-gutter]")
        ->assertScript('document.activeElement.getAttribute("aria-label")', 'Comment')
        ->fill('input[aria-label="Filter files by name"]', 'Rate');

    releaseChanges($page)
        ->waitForText('GitHub returned 502')
        ->assertValue('textarea[aria-label="Comment"]', 'Limits which requests?')
        ->assertScript('document.activeElement.getAttribute("aria-label")', 'Filter files by name')
        ->assertNoJavaScriptErrors();
});

it('does not ask you to choose the lines again for a comment that was already on its way', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    holdChanges($page);
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, 'section[data-file-path="app/Http/Middleware/RateLimit.php"] button[type="submit"]');
    $this->github
        ->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', [
            ...FakeGithub::requestedFrom('octocat'), 'headRefOid' => 'newhead', 'updatedAt' => '2026-10-03T10:00:00Z',
        ])])
        ->withFiles('acme/api', 101, [[
            'filename' => 'app/Http/Middleware/RateLimit.php', 'status' => 'added', 'sha' => 'newblob', 'patch' => "@@ -0,0 +1,2 @@\n+<?php\n+// limit logins",
        ]]);
    clickOnce($page, 'internal:role=button[name="Sync with GitHub"i]')
        ->waitForText('// limit logins')
        ->assertDontSee('Select the lines again');

    releaseChanges($page)
        ->waitForText('Comment added.')
        ->assertDontSee('Select the lines again')
        ->assertNoJavaScriptErrors();
    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments')[0]['commit_id'])->toBe('headsha');
});

it('moves an empty comment box, and one in a file you closed, along with the lines you select', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $this->github->withFiles('acme/api', 101, [
        ['filename' => 'a.txt', 'status' => 'added', 'patch' => "@@ -0,0 +1,2 @@\n+first of a\n+second of a"],
        ['filename' => 'b.txt', 'status' => 'added', 'patch' => "@@ -0,0 +1,2 @@\n+first of b\n+second of b"],
    ]);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('second of b');
    clickOnce($page, '[data-path="a.txt"][data-line="1"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->assertSeeIn('[data-file-path="a.txt"]', 'line 1');
    dragAcrossCode($page, 'a.txt', 2)
        ->assertSeeIn('[data-file-path="a.txt"]', 'line 2')
        ->fill('textarea[aria-label="Comment"]', 'Say what this is.');
    clickOnce($page, '[data-file-path="a.txt"] button[aria-expanded="true"]')
        ->assertNotPresent('textarea[aria-label="Comment"]');
    dragAcrossCode($page, 'b.txt', 1)
        ->assertValue('[data-file-path="b.txt"] textarea[aria-label="Comment"]', 'Say what this is.');
    clickOnce($page, '[data-file-path="b.txt"] button[type="submit"]')
        ->waitForText('Comment added.')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments'))->toHaveCount(1)
        ->and($this->github->sent('POST', '/repos/acme/api/pulls/101/comments')[0])->path->toBe('b.txt')->line->toBe(1);
});

it('lets you copy code or go on with the arrow keys while an empty comment box moves along', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    withConfigFileChangedInTwoPlaces($this->github);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $file = 'section[data-file-path="config/limits.php"]';
    $line = fn (int $number): string => "[data-path=\"config/limits.php\"][data-side=\"RIGHT\"][data-line=\"{$number}\"]";

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('line 12');
    clickOnce($page, "{$line(1)} [data-gutter]");
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->assertScript('document.activeElement.getAttribute("aria-label")', 'Comment');
    $page->page()->locator("{$line(3)} span.whitespace-pre")->dblclick();
    $page->assertSeeIn($file, 'Comment on line 3');
    expect($page->script('getSelection().toString().trim()'))->toBe('3');

    $page->keys(':focus', 'ArrowUp')
        ->assertSeeIn($file, 'Comment on line 2')
        ->keys(':focus', 'ArrowUp')
        ->assertSeeIn($file, 'Comment on line 2 (removed code)')
        ->keys(':focus', 'c')
        ->assertScript('document.activeElement.getAttribute("aria-label")', 'Comment')
        ->assertNoJavaScriptErrors();
});

it('leaves the comment you wrote in a file you closed alone while you go through the files with j', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $this->github->withFiles('acme/api', 101, array_map(
        fn (string $path): array => ['filename' => $path, 'status' => 'added', 'patch' => "@@ -0,0 +1 @@\n+line of {$path}"],
        ['a.txt', 'b.txt', 'c.txt'],
    ));
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('line of c.txt');
    clickOnce($page, '[data-path="b.txt"][data-line="1"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Say what this is.');
    clickOnce($page, 'button[title="Side by side"]')
        ->assertScript('document.activeElement.getAttribute("aria-label")', 'Comment');
    clickOnce($page, '[data-file-path="b.txt"] button[aria-expanded="true"]');
    clickOnce($page, 'button[title="Unified"]');
    clickOnce($page, '[data-path="a.txt"][data-line="1"] span.whitespace-pre')
        ->keys(':focus', 'j')
        ->assertAttribute('[data-file-path="b.txt"]', 'aria-current', 'true')
        ->assertVisible('textarea[aria-label="Comment"]')
        ->keys(':focus', 'x')
        ->assertValue('textarea[aria-label="Comment"]', 'Say what this is.')
        ->assertNoJavaScriptErrors();
});

it('says what became of a comment after you went on to another page', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    holdChanges($page);
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Limits which requests?');
    clickOnce($page, 'section[data-file-path="app/Http/Middleware/RateLimit.php"] button[type="submit"]');
    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->waitForText('Manage repositories');

    releaseChanges($page)
        ->waitForText('Comment added.')
        ->assertPathIs('/repositories')
        ->assertNoJavaScriptErrors();
});

it('keeps a comment on its line while you scroll with the arrow keys or select code somewhere else to copy it', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    clickOnce($page, '[data-path="app/Http/Middleware/RateLimit.php"][data-line="1"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Say what this does, like');
    $page->keys('section[data-file-path="app/Http/Middleware/RateLimit.php"] .diff-table', 'ArrowDown');
    dragAcrossCode($page, 'app/Http/Middleware/RateLimit.php', 2);
    clickOnce($page, 'section[data-file-path="app/Http/Middleware/RateLimit.php"] button[type="submit"]')
        ->waitForText('Comment added.')
        ->assertNoJavaScriptErrors();

    expect($this->github->sent('POST', '/repos/acme/api/pulls/101/comments')[0]['line'])->toBe(1);
});

it('keeps a half-written reply in the diff when new commits move its line and when you switch to side by side', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $path = 'app/Http/Middleware/RateLimit.php';
    $question = FakeGithub::comment('hubot', 'Limits which requests?');
    $reply = "section[data-file-path=\"{$path}\"] textarea[placeholder=\"Write a reply…\"]";
    $this->github->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', [
        'reviewThreads' => ['nodes' => [FakeGithub::reviewThread($path, 2, $question)]],
    ])]);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('Limits which requests?');
    clickOnce($page, "section[data-file-path=\"{$path}\"] button:has-text(\"Write a reply…\")")
        ->fill($reply, 'The ones to');
    $this->github
        ->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', [
            'headRefOid' => 'newhead', 'updatedAt' => '2026-10-03T10:00:00Z', 'reviewThreads' => ['nodes' => [FakeGithub::reviewThread($path, 3, $question)]],
        ])])
        ->withFiles('acme/api', 101, [[
            'filename' => $path, 'status' => 'added', 'sha' => 'newblob', 'patch' => "@@ -0,0 +1,3 @@\n+<?php\n+declare(strict_types=1);\n+// limit requests",
        ]]);
    clickOnce($page, 'internal:role=button[name="Sync with GitHub"i]')
        ->waitForText('declare(strict_types=1);')
        ->assertValue($reply, 'The ones to');
    clickOnce($page, 'button[title="Side by side"]')
        ->assertValue($reply, 'The ones to')
        ->assertNoJavaScriptErrors();
});

it('keeps the conversation and a half-written reply on screen when GitHub cannot be reached', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $comment = 'textarea[placeholder="Add a comment to the pull request…"]';

    $page = visit("/pull-requests/{$pullRequest->id}?tab=conversation")
        ->waitForText('Should the limit be configurable?')
        ->fill($comment, 'Yes, because');
    $this->github->refuseNext('reviewThreads', 403);
    clickOnce($page, 'internal:role=button[name="Refresh from GitHub"i]')
        ->waitForText("Couldn't load the conversation from GitHub")
        ->assertSee('Should the limit be configurable?')
        ->assertValue($comment, 'Yes, because');
    clickOnce($page, 'internal:role=button[name="Retry"i]')
        ->waitForText('Refresh from GitHub')
        ->assertDontSee("Couldn't load the conversation from GitHub")
        ->assertValue($comment, 'Yes, because')
        ->assertNoJavaScriptErrors();
});

it('keeps what you wrote while you look something up on another page', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $comment = 'textarea[placeholder="Add a comment to the pull request…"]';

    $page = visit("/pull-requests/{$pullRequest->id}?tab=conversation")
        ->waitForText('Should the limit be configurable?')
        ->fill($comment, 'Yes, because');
    clickOnce($page, 'internal:role=button[name="Request changes"s]')
        ->fill('#review-body', 'Add tests for');
    clickOnce($page, 'internal:role=button[name="Cancel"s]')
        ->assertNotPresent('#review-body');
    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->waitForText('Manage repositories')
        ->back()
        ->waitForText('Should the limit be configurable?')
        ->assertNotPresent('[role="dialog"]')
        ->assertValue($comment, 'Yes, because');
    clickOnce($page, 'internal:role=button[name="Request changes"s]')
        ->assertValue('#review-body', 'Add tests for')
        ->assertNoJavaScriptErrors();
});

it('says in the dialog why something was refused, in sight in the smallest window', function (Closure $submit, string $reason) {
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $settings->set(AppSettings::ALLOW_CODE_CHANGES, true);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $pullRequest->repository->update(['local_path' => sys_get_temp_dir()]);
    // Enough findings to choose from to make the dialogs taller than the window.
    ReviewFinding::factory()->count(8)->for(ReviewRun::factory()->for($pullRequest))->sequence(fn (Sequence $sequence): array => [
        'pull_request_id' => $pullRequest->id, 'title' => "Finding {$sequence->index}", 'path' => 'app/Http/Middleware/RateLimit.php', 'line' => 2,
    ])->create();
    $page = visit("/pull-requests/{$pullRequest->id}")->resize(960, 640);

    $submit($page, $this->github, $pullRequest);

    $page->waitForText($reason)
        ->assertSeeIn('[role="dialog"] [role="alert"]:visible', $reason)
        ->assertScript(isInSight('[role="dialog"] [role="alert"]'), true)
        ->assertScript(isInSight('[role="dialog"] button[type="submit"]'), true)
        ->assertNoJavaScriptErrors();
})->with([
    'your review' => [function (AwaitableWebpage $page, FakeGithub $github) {
        $github->refuseNext('/pulls/101/reviews', 502);
        clickOnce($page, 'internal:role=button[name="Comment"s]')->fill('#review-body', 'Add tests, please.');
        clickOnce($page, '[role="dialog"] button[type="submit"]');
    }, 'GitHub returned 502'],
    'a finding you post' => [function (AwaitableWebpage $page, FakeGithub $github) {
        $github->refuseNext('/pulls/101/comments', 502);
        clickOnce($page, '[data-finding-row]:has-text("Finding 0") button[title="Post to pull request (p)"]');
        clickOnce($page, '[role="dialog"] button[type="submit"]');
    }, 'GitHub returned 502'],
    'a change you ask Claude for' => [function (AwaitableWebpage $page, FakeGithub $github, PullRequest $pullRequest) {
        clickOnce($page, 'internal:role=button[name="Fix with Claude"s]')->fill('#fix-instructions', 'Make the limit configurable.');
        CodeChange::factory()->for($pullRequest)->create(['status' => CodeChangeStatus::Running]);
        clickOnce($page, '[role="dialog"] button[type="submit"]');
    }, 'Claude is already working on this pull request.'],
]);

it('leaves the dialog you opened next alone when what you sent before is done, and shows its message once you close it', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    [$first, $second] = ReviewFinding::factory()->count(2)->for(ReviewRun::factory()->for($pullRequest))->sequence(
        ['title' => 'Limit is applied before authentication'],
        ['title' => 'The limit cannot be changed'],
    )->create(['pull_request_id' => $pullRequest->id, 'path' => 'app/Http/Middleware/RateLimit.php', 'line' => 2])->all();
    $post = fn (ReviewFinding $finding): string => "[data-finding-row]:has-text(\"{$finding->title}\") button[title=\"Post to pull request (p)\"]";

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->assertSee($first->title);
    // The seconds a message stays go by fifty times as fast.
    $page->script('() => { const setRealInterval = window.setInterval; window.setInterval = (callback, delay, ...rest) => setRealInterval(callback, delay === 1000 ? 20 : delay, ...rest); }');
    holdChanges($page);
    clickOnce($page, $post($first));
    clickOnce($page, '[role="dialog"] button[type="submit"]');
    clickOnce($page, 'internal:role=button[name="Cancel"s]')
        ->assertNotPresent('[role="dialog"]');
    clickOnce($page, $post($second))
        ->fill('[role="dialog"] textarea', 'Please make this configurable.');

    releaseChanges($page)
        ->waitForText('Comment added to the pull request.')
        ->wait(0.5)
        ->assertSee('Comment added to the pull request.')
        ->assertValue('[role="dialog"] textarea', 'Please make this configurable.');
    clickOnce($page, 'internal:role=button[name="Cancel"s]')
        ->assertDontSee('Comment added to the pull request.')
        ->assertNoJavaScriptErrors();
    expect($first->fresh()->posted_at)->not->toBeNull()
        ->and($second->fresh()->posted_at)->toBeNull();
});

it('starts the next review with an empty message, also when the last one was refused at first', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $this->github->refuseNext('/pulls/101/reviews', 502);

    $page = visit("/pull-requests/{$pullRequest->id}");
    clickOnce($page, 'internal:role=button[name="Request changes"s]')
        ->fill('#review-body', 'Add tests, please.');
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->waitForText('GitHub returned 502')
        ->assertValue('#review-body', 'Add tests, please.');
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->waitForText('Changes requested.')
        ->assertNotPresent('[role="dialog"]');
    clickOnce($page, 'internal:role=button[name="Approve"s]')
        ->assertValue('#review-body', '')
        ->assertNoJavaScriptErrors();
});

it('marks files too short to scroll to one after the other with v', function () {
    $short = "@@ -0,0 +1 @@\n+one line";
    $this->github->withFiles('acme/api', 101, [
        ['filename' => 'a.txt', 'status' => 'added', 'patch' => $short],
        ['filename' => 'b.txt', 'status' => 'added', 'patch' => $short],
        ['filename' => 'c.txt', 'status' => 'added', 'patch' => $short],
    ]);
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('c.txt');
    $page->keys('#app', ['j', 'j']);
    $page->assertAttribute('[data-file-path="b.txt"]', 'aria-current', 'true');

    trackRequests($page);
    $page->keys('#app', ['v', 'v']);
    waitForRequests($page);

    $page->assertSee('2 of 3 files viewed')
        ->assertNoJavaScriptErrors();
    expect(PullRequestFileView::pluck('path')->sort()->values()->all())->toBe(['b.txt', 'c.txt']);
});

it('marks the file you are in viewed with v, also when it is too short to scroll to', function (Closure $goToFile) {
    $short = "@@ -0,0 +1 @@\n+one line";
    $this->github->withFiles('acme/api', 101, [
        ['filename' => 'a.txt', 'status' => 'added', 'patch' => $short],
        ['filename' => 'b.txt', 'status' => 'added', 'patch' => $short],
        ['filename' => 'c.txt', 'status' => 'added', 'patch' => $short],
    ]);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('c.txt');

    $goToFile($page);
    trackRequests($page);
    $page->keys('#app', 'v');
    waitForRequests($page);

    $page->assertSee('1 of 3 files viewed')
        ->assertNoJavaScriptErrors();
    expect(PullRequestFileView::pluck('path')->all())->toBe(['b.txt']);
})->with([
    'after clicking in it' => [fn (AwaitableWebpage $page) => $page->click('[data-path="b.txt"][data-line="1"] span.whitespace-pre')],
    'after selecting a line in it with the arrow keys' => [fn (AwaitableWebpage $page) => $page->keys('[data-file-path="b.txt"] .diff-table', 'ArrowDown')],
    'after closing it with the space bar in a page that scrolls' => [fn (AwaitableWebpage $page) => $page->resize(960, 400)->keys('[data-file-path="b.txt"] button[aria-expanded]', ' ')],
]);

it('keeps what you ask Claude to change as it is while it is being sent, and closes the dialog once it started', function () {
    Queue::fake([MakeCodeChanges::class]);
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::ALLOW_CODE_CHANGES, true);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $pullRequest->repository->update(['local_path' => sys_get_temp_dir()]);
    ReviewFinding::factory()->for(ReviewRun::factory()->for($pullRequest))->create(['pull_request_id' => $pullRequest->id, 'title' => 'The limit cannot be changed']);

    $page = visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('The limit cannot be changed');
    clickOnce($page, 'internal:role=button[name="Fix with Claude"s]')
        ->fill('#fix-instructions', 'Make the limit configurable.');
    holdChanges($page);
    clickOnce($page, '[role="dialog"] button[type="submit"]')
        ->assertDisabled('[role="dialog"] [role="checkbox"]')
        ->assertAttribute('[role="dialog"] [data-target="pull_request_branch"]', 'aria-disabled', 'true');
    $page->script('() => document.querySelectorAll("[role=dialog] [role=checkbox], [role=dialog] [role=radio], [role=dialog] button.underline-offset-2").forEach((button) => button.click())');

    releaseChanges($page)
        ->waitForText('Claude is working on the changes')
        ->assertNotPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();
    expect(CodeChange::sole()->instructions)->toBe('Make the limit configurable.');
});

it('says that a comment could not be taken out of your review after you closed the dialog', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    $comment = PendingReviewComment::factory()->for($pullRequest)->create(['path' => 'app/Http/Middleware/RateLimit.php', 'line' => 2]);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('// limit requests');
    clickOnce($page, 'internal:role=button[name="Finish your review"i]');
    holdChanges($page);
    clickOnce($page, '[role="dialog"] [aria-label="Remove pending comment"]');
    clickOnce($page, 'internal:role=button[name="Cancel"s]')
        ->assertNotPresent('[role="dialog"]');
    $comment->delete();

    releaseChanges($page)
        ->waitForText('no longer in PRism')
        ->assertNoJavaScriptErrors();
});

it('shows code in a list Claude writes as code', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewRun::factory()->for($pullRequest)->create(['summary' => <<<'MARKDOWN'
        1. Reset the window:
           ```php title="app/RateLimit.php"
           if ($expired) {

               $this->reset();
           }
           ```
           Then test **that**.
        2. Rename the class.
        MARKDOWN]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Reset the window:')
        ->assertScript('[...document.querySelectorAll("ol:has(pre) > li")].map((item) => [...item.childNodes].map((node) => node.textContent))', [
            ['Reset the window:', "if (\$expired) {\n\n    \$this->reset();\n}", 'Then test ', 'that', '.'],
            ['Rename the class.'],
        ])
        ->assertNoJavaScriptErrors();
});

it('keeps a pending comment in sight when its file is no longer in the pull request, and takes it out of the review', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    PendingReviewComment::factory()->for($pullRequest)->create(['path' => 'config/old-limits.php', 'line' => 2, 'body' => 'Drop this file, please.']);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=files")
        ->waitForText('Pending comments on files no longer in this pull request')
        ->assertSeeIn('[data-pending-comment-id]', 'Drop this file, please.');
    clickOnce($page, 'internal:role=button[name="Finish your review"i]')
        ->assertSeeIn('[role="dialog"]', 'Drop this file, please.');
    clickOnce($page, '[role="dialog"] [aria-label="Remove pending comment"]')
        ->waitForText('Comment removed from your review.')
        ->assertDontSee('Drop this file, please.')
        ->assertNoJavaScriptErrors();

    expect(PendingReviewComment::count())->toBe(0);
});

it('says when a finding you attach was found on an earlier commit', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_POSTING_FINDINGS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    ReviewFinding::factory()->for(ReviewRun::factory()->for($pullRequest)->create(['head_sha' => 'olderhead']))->create([
        'title' => 'Window is never reset', 'path' => 'app/Http/Middleware/RateLimit.php', 'line' => 2,
    ]);

    $page = visit("/pull-requests/{$pullRequest->id}");
    clickOnce($page, 'internal:role=button[name="Comment"s]')
        ->assertSeeIn('[role="dialog"] ul', 'found on an earlier commit')
        ->assertSeeIn('[role="dialog"]', 'The ones found on an earlier commit are posted on that commit')
        ->assertNoJavaScriptErrors();
});

it('brings the whole page up to a commit it first sees in the changed files', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);
    // Nothing PRism has synced is out of date, so opening the page reads nothing from GitHub.
    $pullRequest->update(['conversation' => ['threads' => [], 'comments' => [], 'reviews' => []], 'conversation_synced_at' => $pullRequest->github_updated_at]);
    $this->github->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting per client', [
        'headRefOid' => 'newhead', 'updatedAt' => '2026-10-03T10:00:00Z',
    ])]);

    visit("/pull-requests/{$pullRequest->id}")
        ->assertSee('Add rate limiting')
        ->assertDontSee('Add rate limiting per client')
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('Add rate limiting per client')
        ->assertNoJavaScriptErrors();

    expect($pullRequest->fresh())->head_sha->toBe('newhead')->files_head_sha->toBe('newhead');
});

it('keeps a reply Claude drafted while others comment, until you reply yourself', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    $pullRequest = PullRequest::firstWhere('number', 101);
    $asked = FakeGithub::comment('hubot', 'Should the limit be configurable?');
    $askedInCode = FakeGithub::comment('hubot', 'Limits which requests?');
    $onGithub = fn (string $login, string $body): FakeGithub => $this->github->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', [
        'conversation' => ['nodes' => [$asked, FakeGithub::comment($login, $body)]],
        'reviewThreads' => ['nodes' => [FakeGithub::reviewThread('app/Http/Middleware/RateLimit.php', 2, $askedInCode, FakeGithub::comment($login, $body))]],
    ])]);
    ReplyDraft::factory()->for($pullRequest)->create([
        'comment_node_id' => $asked['id'], 'comment_type' => CommentKind::Conversation, 'body' => 'Yes, in the config file.',
    ]);
    ReplyDraft::factory()->for($pullRequest)->create(['comment_node_id' => $askedInCode['id'], 'body' => 'Only the ones to the API.']);

    $onGithub('hubot', 'Any news?');
    $page = visit("/pull-requests/{$pullRequest->id}?tab=conversation")
        ->waitForText('Any news?')
        ->assertSee('Yes, in the config file.')
        ->assertSee('Only the ones to the API.');

    $onGithub('octocat', 'It is now.');
    clickOnce($page, 'internal:role=button[name="Refresh from GitHub"i]')
        ->waitForText('It is now.')
        ->assertDontSee('Yes, in the config file.')
        ->assertDontSee('Only the ones to the API.')
        ->assertNoJavaScriptErrors();
});

it('shows that a pull request was merged when you refresh it, also without new comments', function () {
    $pullRequest = PullRequest::firstWhere('number', 101);

    $page = visit("/pull-requests/{$pullRequest->id}?tab=conversation")
        ->waitForText('Should the limit be configurable?')
        ->assertDontSee('Merged');
    $this->github->merge('acme/api', 101);
    clickOnce($page, 'internal:role=button[name="Refresh from GitHub"i]')
        ->waitForText('Merged')
        ->assertNoJavaScriptErrors();
});
