<?php

use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Enums\NotificationSound;
use App\Models\CodeQuestion;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Services\AppLock;
use App\Services\AppSettings;
use App\Services\DownloadedUpdate;
use App\Services\UpdateChecker;
use Tests\Browser\Support\FakeGithub;

/**
 * JavaScript that gives the text of the option picked in a list. Browsers draw the options themselves, so they don't
 * count as visible.
 */
function pickedOption(string $list): string
{
    return "document.querySelector('{$list}').selectedOptions[0].textContent.trim()";
}

beforeEach(function () {
    onboardedAccount(['login' => 'octocat', 'name' => 'The Octocat']);
});

it('shows your GitHub account, teams and tracked repositories', function () {
    trackedRepository('acme/api');
    (new FakeGithub)->withTeam('acme', 'reviewers')->fake();
    syncFromGithub();

    visit('/settings/github')
        ->assertSee('The Octocat')
        ->assertSee('@octocat')
        ->assertSee('Your teams')
        ->assertSee('reviewers')
        ->assertSee('Tracked repositories')
        ->assertSee('api')
        ->assertNoJavaScriptErrors();
});

it('tracks a repository picked from your GitHub repositories and syncs its pull requests', function () {
    trackedRepository('acme/api');
    (new FakeGithub)
        ->withRepository('acme/api')
        ->withRepository('acme/web')
        ->withPullRequests('acme/web', [FakeGithub::pullRequest(201, 'Redesign settings')])
        ->fake();

    $page = visit('/settings/github');
    trackRequests($page);
    clickOnce($page, 'Add or remove repositories')
        ->waitForText('Tracked');
    clickOnce($page, 'label:has-text("acme/web")');
    clickOnce($page, 'internal:role=button[name="Save (2)"s]');
    waitForRequests($page);

    $page->navigate('/settings/github')
        ->assertSee('web')
        ->assertNoJavaScriptErrors();

    expect(Repository::query()->tracked()->pluck('full_name')->sort()->values()->all())->toBe(['acme/api', 'acme/web'])
        ->and(PullRequest::query()->pluck('title')->all())->toBe(['Redesign settings']);
});

it('reconnects GitHub and comes back to the settings without going through setup again', function () {
    GithubAccount::current()->update(['github_id' => FakeGithub::USER_ID]);
    trackedRepository('acme/api');
    (new FakeGithub)->fake();

    $page = visit('/settings/github');
    clickOnce($page, 'Reconnect')
        ->waitForText('Reconnect GitHub')
        ->assertPathIs('/onboarding/github')
        ->assertMissing('[aria-label="Setup steps"]')
        ->assertSee('Connected as @octocat');
    clickOnce($page, 'Back to Settings')
        ->waitForText('Tracked repositories')
        ->assertPathIs('/settings/github');
    clickOnce($page, 'Reconnect')
        ->waitForText('Reconnect GitHub')
        ->fill('#github-token', 'ghp_test');
    clickOnce($page, 'internal:role=button[name="Connect"s]')
        ->waitForText('Reconnected to GitHub as @octocat.')
        ->assertPathIs('/settings/github')
        ->assertSee('Tracked repositories')
        ->assertNoJavaScriptErrors();

    expect(GithubAccount::sole()->token)->toBe('ghp_test');
});

it('says when Claude Code is not installed', function () {
    visit('/settings/claude')
        ->assertSee("Claude Code wasn't found")
        ->assertNoJavaScriptErrors();
});

it('lets you pick the model and how hard Claude thinks from a list', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::CLAUDE_MODEL, 'opus');
    $page = visit('/settings/claude')
        ->assertSelected('#claude-model', 'opus')
        ->assertSelected('#claude-effort', 'medium')
        ->assertScript(pickedOption('#claude-effort'), 'Medium (default)');
    trackRequests($page);
    $page->select('#claude-model', 'claude-opus-5-6')
        ->select('#claude-effort', 'xhigh');
    clickOnce($page, 'Save');
    waitForRequests($page);

    $page->navigate('/settings/claude')
        ->assertScript(pickedOption('#claude-model'), 'Opus 5.6')
        ->assertSelected('#claude-effort', 'xhigh')
        ->assertMissing('#claude-model-name')
        ->assertNoJavaScriptErrors();

    expect(app(AppSettings::class))
        ->claudeModel()->toBe('claude-opus-5-6')
        ->claudeEffort()->toBe(ClaudeEffort::ExtraHigh);
});

it('takes the name of a model that is not in the list', function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::CLAUDE_MODEL, 'claude-test-1');
    $page = visit('/settings/claude')
        ->assertScript(pickedOption('#claude-model'), 'Another model…')
        ->assertValue('#claude-model-name', 'claude-test-1');
    trackRequests($page);
    $page->fill('#claude-model-name', 'claude-test-2');
    clickOnce($page, 'Save');
    waitForRequests($page);
    expect(app()->build(AppSettings::class)->claudeModel())->toBe('claude-test-2');

    // Picking "Another model…" by itself changes nothing: the name of the picked model stays until another is typed.
    $page->select('#claude-model', 'claude-opus-5-6')
        ->assertMissing('#claude-model-name')
        ->select('#claude-model', '*')
        ->assertValue('#claude-model-name', 'claude-opus-5-6');

    $page->select('#claude-model', '')
        ->assertMissing('#claude-model-name');
    clickOnce($page, 'Save');
    waitForRequests($page);
    $page->assertNoJavaScriptErrors();

    expect(app()->build(AppSettings::class)->claudeModel())->toBeNull();
});

it('saves the review prompt and what Claude may do', function () {
    (new FakeGithub)->fake();
    $page = visit('/settings/review');
    trackRequests($page);
    $page->fill('#review-prompt', 'Review {repository}#{number} for security problems only.');
    clickOnce($page, '#allow_posting_findings');
    clickOnce($page, '#keep_awaiting_after_comments');
    clickOnce($page, '#keep_answered_team_requests');
    clickOnce($page, 'Save');
    waitForRequests($page);

    $page->navigate('/settings/review')
        ->assertValue('#review-prompt', 'Review {repository}#{number} for security problems only.')
        ->assertSee('Your review queue')
        ->assertNoJavaScriptErrors();

    $settings = app(AppSettings::class);
    expect($settings->reviewPrompt())->toBe('Review {repository}#{number} for security problems only.')
        ->and($settings->allowsPostingFindings())->toBeTrue()
        ->and($settings->keepsAwaitingAfterComments())->toBeTrue()
        ->and($settings->keepsAnsweredTeamRequests())->toBeTrue();
});

it('chooses how many reviews run at once, two unless you change it', function () {
    $page = visit('/settings/review')->assertValue('#review_runners', '2');
    trackRequests($page);
    $page->select('#review_runners', '3');
    clickOnce($page, 'Save');
    waitForRequests($page);

    $page->navigate('/settings/review')
        ->assertValue('#review_runners', '3')
        ->assertNoJavaScriptErrors();

    expect(app(AppSettings::class)->reviewRunners())->toBe(3);
});

it('saves which desktop alerts you get and their sound', function () {
    $page = visit('/settings/notifications');
    trackRequests($page);
    clickOnce($page, '#mentions');
    clickOnce($page, 'label[for="sound"]')
        ->assertScript('document.activeElement?.id', 'sound')
        ->select('#sound', 'none');
    clickOnce($page, 'Save');
    waitForRequests($page);

    $page->navigate('/settings/notifications')
        ->assertSelected('#sound', 'none')
        ->assertNoJavaScriptErrors();

    $settings = app(AppSettings::class);
    expect($settings->notificationSound())->toBe(NotificationSound::None)
        ->and($settings->get('notifications.mentions'))->toBeFalse();
});

it('puts the gap and the dividing line above each row after the first, so a hidden error under a row adds no space', function () {
    visit('/settings/notifications')
        ->assertScript(<<<'JS'
            function () {
                const [first, second] = document.querySelector('form .divide-y').children;
                const stack = first.querySelector('.space-y-1');
                const text = stack.querySelector('p');
                const round = (value) => Math.round(value * 100) / 100;

                const top = text.getBoundingClientRect().top;
                stack.classList.remove('space-y-1');
                const topWithoutGap = text.getBoundingClientRect().top;
                stack.classList.add('space-y-1');

                return [
                    // The text sits 4px under its label.
                    round(top - topWithoutGap),
                    // Nothing is left under the text for the error message that is not shown.
                    round(stack.getBoundingClientRect().bottom - text.getBoundingClientRect().bottom),
                    // The first row has no line of its own; the second has one above it.
                    first.offsetHeight - first.clientHeight,
                    second.clientTop,
                ].join(' ');
            }
            JS, '4 0 0 1')
        ->assertNoJavaScriptErrors();
});

it('turns on the app lock with a PIN', function () {
    $page = visit('/settings/security');
    trackRequests($page);
    clickOnce($page, '#lock_enabled')
        ->fill('#pin', '2468')
        ->fill('#pin_confirmation', '2468');
    clickOnce($page, 'Save');
    waitForRequests($page);

    $page->navigate('/settings/security')
        ->assertNoJavaScriptErrors();

    expect(app(AppSettings::class)->isAppLockEnabled())->toBeTrue();
});

it('asks for the current PIN before the lock is made less strict', function () {
    app(AppLock::class)->setPin('2468');
    app(AppSettings::class)->set(AppSettings::APP_LOCK_ENABLED, true);
    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests')
        ->navigate('/settings/security')
        ->assertMissing('#current_pin')
        ->select('#auto_lock_minutes', '0')
        ->assertSee('Enter your current PIN to make the lock less strict.')
        ->fill('#current_pin', '2468');
    trackRequests($page);
    clickOnce($page, 'Save');
    waitForRequests($page);

    $page->assertMissing('#current_pin')
        ->assertNoJavaScriptErrors();
    expect(app(AppSettings::class)->autoLockMinutes())->toBe(0);
});

it('switches to dark mode and an accent colour, and keeps them on every page', function () {
    visit('/settings/appearance')
        ->click('Dark')
        ->click('Violet')
        ->assertScript('document.documentElement.classList.contains("dark")', true)
        ->assertScript('document.documentElement.dataset.accent', 'violet')
        ->navigate('/')
        ->assertScript('document.documentElement.classList.contains("dark")', true)
        ->assertScript('document.documentElement.dataset.accent', 'violet')
        ->assertNoJavaScriptErrors();
});

it('turns meme reactions on, remembers it and shows one', function () {
    $page = visit('/settings/appearance')
        ->assertAttribute('#meme-reactions', 'aria-checked', 'false')
        ->assertDontSee('Show me one');
    clickOnce($page, '#meme-reactions');
    clickOnce($page, 'Show me one')
        ->assertPresent('[data-meme-reaction] figcaption')
        ->navigate('/settings/appearance')
        ->assertScript('localStorage.getItem("prism.meme-reactions")', 'true')
        ->assertAttribute('#meme-reactions', 'aria-checked', 'true');
    clickOnce($page, '#meme-reactions')
        ->assertScript('localStorage.getItem("prism.meme-reactions")', 'false')
        ->assertDontSee('Show me one')
        ->assertNoJavaScriptErrors();
});

it('shows the version and the changelog', function () {
    config(['prism.version' => '1.2.3']);

    visit('/settings/about')
        ->assertSee('Version 1.2.3')
        ->assertSee('Updates')
        ->assertSee('Changelog')
        ->assertNoJavaScriptErrors();
});

it('says how a new version gets installed', function (bool $installsUpdates, string $explanation) {
    config(['prism.version' => '1.2.3']);
    // Only an installed copy of the desktop app installs updates, and a browser test can't be one.
    $updates = Mockery::mock(UpdateChecker::class, [app(AppSettings::class), app(DownloadedUpdate::class)])->makePartial();
    $updates->shouldReceive('installsUpdates')->andReturn($installsUpdates);
    app()->instance(UpdateChecker::class, $updates);
    app(AppSettings::class)->set(UpdateChecker::LATEST_RELEASE, [
        'version' => '1.3.0',
        'name' => 'v1.3.0',
        'url' => 'https://example.com/releases/v1.3.0',
        'download_url' => 'https://example.com/PRism-1.3.0-setup.exe',
        'notes' => '',
        'published_at' => null,
    ]);

    visit('/settings/about')
        ->assertSee('Version 1.3.0 is available')
        ->assertSee($explanation)
        ->assertNoJavaScriptErrors();
})->with([
    'a copy that installs updates' => [true, 'Download and install fetches this version in the background, then asks whether to restart'],
    'a copy that does not' => [false, 'Install the new version over this one'],
]);

it('restarts to install a new version once it has downloaded', function () {
    config(['prism.version' => '1.2.3']);
    // Only an installed copy of the desktop app downloads updates and can restart itself, and a browser test can't be one.
    $updates = Mockery::mock(UpdateChecker::class, [app(AppSettings::class), app(DownloadedUpdate::class)])->makePartial();
    $updates->shouldReceive('installsUpdates')->andReturn(true);
    $updates->shouldReceive('readyVersion')->andReturn('1.3.0');
    $updates->shouldReceive('restartAndInstall')->once();
    app()->instance(UpdateChecker::class, $updates);
    ReviewRun::factory()->running()->create();

    $page = visit('/settings/about');
    clickOnce($page, 'internal:role=button[name="Later"s]')
        ->assertMissing('[role="dialog"]')
        ->assertSee('Version 1.3.0 is ready to install')
        ->assertSee('Restart to update: v1.3.0')
        ->assertSee('Claude is working on 1 task. Restarting stops it.')
        ->assertMissing('internal:role=button[name="Download"s]');

    clickOnce($page, 'Restart and install')
        ->assertSee('Restarting to install version 1.3.0')
        ->assertNoJavaScriptErrors();
});

it('downloads a new version from the About page and says so while it downloads', function () {
    config(['prism.version' => '1.2.3']);
    // Only an installed copy of the desktop app downloads updates, and a browser test can't be one.
    $downloadStarted = false;
    $updates = Mockery::mock(UpdateChecker::class, [app(AppSettings::class), app(DownloadedUpdate::class)])->makePartial();
    $updates->shouldReceive('installsUpdates')->andReturn(true);
    $updates->shouldReceive('download')->once()->andReturnUsing(function () use (&$downloadStarted): bool {
        return $downloadStarted = true;
    });
    $updates->shouldReceive('isDownloading')->andReturnUsing(function () use (&$downloadStarted): bool {
        return $downloadStarted;
    });
    app()->instance(UpdateChecker::class, $updates);
    app(AppSettings::class)->set(UpdateChecker::LATEST_RELEASE, [
        'version' => '1.3.0',
        'name' => 'v1.3.0',
        'url' => 'https://example.com/releases/v1.3.0',
        'download_url' => 'https://example.com/PRism-1.3.0-arm64.dmg',
        'notes' => '',
        'published_at' => null,
    ]);

    $page = visit('/settings/about')
        ->assertSee('Version 1.3.0 is available')
        ->assertPresent('internal:role=button[name="Download installer"s]');

    clickOnce($page, 'internal:role=button[name="Download and install"s]')
        ->waitForText('Downloading version 1.3.0…')
        ->assertSee('Version 1.3.0 is downloading')
        ->assertSee('asks whether to restart once this version has downloaded')
        ->assertPresent('[role="status"]:has-text("Downloading…")')
        ->assertMissing('internal:role=button[name="Download and install"s]')
        ->assertNoJavaScriptErrors();
});

it('lets the user choose to start each download themselves', function () {
    // Only an installed copy of the desktop app downloads updates, and a browser test can't be one.
    $updates = Mockery::mock(UpdateChecker::class, [app(AppSettings::class), app(DownloadedUpdate::class)])->makePartial();
    $updates->shouldReceive('installsUpdates')->andReturn(true);
    app()->instance(UpdateChecker::class, $updates);

    $page = visit('/settings/about')
        ->assertAttribute('#download-automatically', 'aria-checked', 'true')
        ->assertSee('downloads them and installs them when you restart or quit');

    clickOnce($page, '#download-automatically')
        ->waitForText('New versions are no longer downloaded by themselves.')
        ->assertAttribute('#download-automatically', 'aria-checked', 'false')
        ->assertSee('tells you when one is out')
        ->assertNoJavaScriptErrors();

    expect(app(AppSettings::class)->downloadsUpdatesAutomatically())->toBeFalse();
});

it('asks whether to restart once a new version has downloaded, and only once when the answer is later', function () {
    // Only an installed copy of the desktop app downloads updates, and a browser test can't be one.
    $updates = Mockery::mock(UpdateChecker::class, [app(AppSettings::class), app(DownloadedUpdate::class)])->makePartial();
    $updates->shouldReceive('installsUpdates')->andReturn(true);
    $updates->shouldReceive('readyVersion')->andReturn('1.3.0');
    $updates->shouldReceive('restartAndInstall')->never();
    app()->instance(UpdateChecker::class, $updates);

    $page = visit('/')
        ->assertPresent('[role="dialog"]:has-text("Version 1.3.0 is ready to install")')
        ->assertSee('Restart now to install it, or carry on and it is installed when you quit')
        // A stray Enter or Space while typing must not restart the app or leave the page.
        ->assertScript('document.activeElement?.textContent?.trim()', 'Later');

    clickOnce($page, 'internal:role=button[name="Later"s]')
        ->assertMissing('[role="dialog"]')
        ->assertSee('Restart to update: v1.3.0')
        ->navigate('/')
        ->assertSee('Restart to update: v1.3.0')
        ->assertMissing('[role="dialog"]')
        ->assertNoJavaScriptErrors();
});

it('restarts from the prompt to install a new version that has downloaded', function () {
    // Only an installed copy of the desktop app downloads updates and can restart itself, and a browser test can't be one.
    $updates = Mockery::mock(UpdateChecker::class, [app(AppSettings::class), app(DownloadedUpdate::class)])->makePartial();
    $updates->shouldReceive('installsUpdates')->andReturn(true);
    $updates->shouldReceive('readyVersion')->andReturn('1.3.0');
    $updates->shouldReceive('restartAndInstall')->once();
    app()->instance(UpdateChecker::class, $updates);
    ReviewRun::factory()->running()->create();

    $page = visit('/')->assertSee('Claude is working on 1 task. Restarting stops it.');

    clickOnce($page, 'internal:role=button[name="Restart now"s]')
        ->waitForText('Restarting to install version 1.3.0')
        ->assertMissing('[role="dialog"]')
        ->assertNoJavaScriptErrors();
});

it('marks Settings in the header and the section in the settings menu as the current page on every settings page', function () {
    visit('/settings/notifications')
        ->assertScript('[...document.querySelectorAll(\'aside a[aria-current="page"]\')].map((link) => link.textContent.trim()).join()', 'Notifications')
        ->assertAttribute('[data-header-link="settings"]', 'aria-current', 'page')
        ->assertAttributeMissing('[data-header-link="inbox"]', 'aria-current')
        ->assertMissing('[data-sidebar="menu-button"][data-active="true"]')
        ->assertNoJavaScriptErrors();
});

it('opens Settings from the header', function () {
    trackedRepository('acme/api');
    (new FakeGithub)->fake();

    $page = visit('/repositories')->assertAttributeMissing('[data-header-link="settings"]', 'aria-current');

    clickOnce($page, '[data-header-link="settings"]')
        ->waitForText('Connections, the AI review prompt and what the app may write to GitHub')
        ->assertAttribute('[data-header-link="settings"]', 'aria-current', 'page')
        ->assertNoJavaScriptErrors();
});

it('shows what the review runners are doing right now under the setting for how many there are', function () {
    ReviewRun::factory()->running()->create();
    CodeQuestion::factory()->queued()->create();

    visit('/settings/review')
        ->assertSeeIn('[data-runners-now]', '1 of 2 runners busy')
        ->assertSeeIn('[data-runners-now]', '1 waiting')
        ->assertCount('[data-runners-now] [data-busy="true"]', 1)
        ->assertCount('[data-runners-now] [data-busy="false"]', 1)
        ->assertNoJavaScriptErrors();
});

it('asks before leaving a settings page with unsaved changes', function () {
    $page = visit('/settings/notifications');
    $page->script('function () { window.__confirmations = []; window.confirm = (message) => { window.__confirmations.push(message); return false; }; }');

    clickOnce($page, '#mentions');
    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->assertPathIs('/settings/notifications')
        ->assertScript('document.querySelector("#mentions").getAttribute("aria-checked")', 'false');

    expect($page->script('window.__confirmations'))->toBe(['You have unsaved changes. Leave without saving?']);

    $page->script('function () { window.confirm = () => true; }');
    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->waitForText('Manage repositories')
        ->assertPathIs('/repositories')
        ->assertNoJavaScriptErrors();

    expect(app(AppSettings::class)->get('notifications.mentions'))->toBeNull();
});

it('leaves a settings page without asking once the changes are saved', function () {
    $page = visit('/settings/review');
    $page->script('function () { window.__confirmations = []; window.confirm = (message) => { window.__confirmations.push(message); return false; }; }');

    trackRequests($page);
    clickOnce($page, '#allow_posting_findings');
    clickOnce($page, 'Save');
    waitForRequests($page);

    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->waitForText('Manage repositories')
        ->assertPathIs('/repositories')
        ->assertNoJavaScriptErrors();

    expect($page->script('window.__confirmations'))->toBe([])
        ->and(app(AppSettings::class)->allowsPostingFindings())->toBeTrue();
});
