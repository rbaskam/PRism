<?php

use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\AppLock;
use App\Services\AppSettings;
use Pest\Browser\Api\AwaitableWebpage;
use Tests\Browser\Support\FakeGithub;

/**
 * Open a page of the app, unlocking it with the PIN.
 */
function unlockedAt(string $path): AwaitableWebpage
{
    $page = visit($path)
        ->fill('#pin', '2468');

    return clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->assertPathIs((string) parse_url($path, PHP_URL_PATH));
}

/**
 * Stay away until the app has locked itself, and come back to its lock screen.
 */
function comeBackAfterItLocked(AwaitableWebpage $page): AwaitableWebpage
{
    app(AppSettings::class)->set(AppSettings::APP_LOCK_AUTO_LOCK_MINUTES, 5);
    test()->travel(6)->minutes();
    // The browser's clock moves on too: it reports activity at most every 30 seconds, and the mouse may just have moved.
    $page->script('function () { const now = Date.now; Date.now = () => now() + 6 * 60 * 1000; window.dispatchEvent(new KeyboardEvent("keydown", { key: "Shift" })); }');

    return $page->waitForText('Enter your PIN to continue.')
        ->assertPathIs('/lock');
}

/**
 * Stay away until the app has locked itself, come back and unlock it.
 */
function comeBackAndUnlock(AwaitableWebpage $page): AwaitableWebpage
{
    comeBackAfterItLocked($page)->fill('#pin', '2468');

    return clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->assertPathIsNot('/lock');
}

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
    app(AppLock::class)->setPin('2468');
    app(AppSettings::class)->set(AppSettings::APP_LOCK_ENABLED, true);
});

it('asks for the PIN before showing anything', function () {
    $page = visit('/')
        ->assertPathIs('/lock')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests')
        ->assertPathIs('/')
        ->assertNoJavaScriptErrors();
});

it('stays locked when the PIN is wrong', function () {
    $page = visit('/')
        ->fill('#pin', '1357');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('That PIN is not right.')
        ->assertPathIs('/lock')
        ->assertNoJavaScriptErrors();
});

it('stays unlocked while you type, even with no page loads', function () {
    app(AppSettings::class)->set(AppSettings::APP_LOCK_AUTO_LOCK_MINUTES, 5);
    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests');
    $this->travel(4)->minutes();

    trackRequests($page);
    $page->keys('#app', 'a');
    waitForRequests($page);
    $this->travel(4)->minutes();

    $page->navigate('/repositories')
        ->assertPathIs('/repositories')
        ->assertNoJavaScriptErrors();
});

it('still locks once you stop using the app', function () {
    app(AppSettings::class)->set(AppSettings::APP_LOCK_AUTO_LOCK_MINUTES, 5);
    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests');
    $this->travel(6)->minutes();

    $page->navigate('/repositories')
        ->assertPathIs('/lock')
        ->assertNoJavaScriptErrors();
});

it('still locks while a page that refreshes itself is left open', function (Closure $pageLeftOpen) {
    app(AppSettings::class)->set(AppSettings::APP_LOCK_AUTO_LOCK_MINUTES, 5);
    trackedRepository('acme/api');
    [$link, $path] = $pageLeftOpen();
    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests');
    // These pages refresh themselves every minute. Make that four times a second, and count the answers they get.
    $page->script(<<<'JS'
        function () {
            const setRealInterval = window.setInterval;
            window.setInterval = (callback, delay, ...rest) => setRealInterval(callback, delay === 60000 ? 250 : delay, ...rest);
            window.__answers = 0;
            const realFetch = window.fetch;
            window.fetch = (...args) => realFetch(...args).finally(() => window.__answers++);
            const realSend = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.send = function (...args) {
                this.addEventListener('loadend', () => window.__answers++, { once: true });
                return realSend.apply(this, args);
            };
        }
        JS);
    // Open the page from inside the app, so it starts refreshing with the faster timer.
    clickOnce($page, '[data-sidebar="menu-button"][href$="/repositories"]')
        ->waitForText('Manage repositories');
    clickOnce($page, $link)
        ->assertPathIs($path);

    // Four minutes on, the page has refreshed itself: wait for two answers, so one was asked for after the clock moved.
    $this->travel(4)->minutes();
    $page->script('function () { const seen = window.__answers; return new Promise((resolve) => { const check = () => (window.__answers >= seen + 2 ? resolve(true) : setTimeout(check, 25)); check(); }); }');
    // Those refreshes aren't the user, so two minutes later the app has been idle for six, and the next one locks it.
    $this->travel(2)->minutes();

    $page->waitForText('Enter your PIN to continue.')
        ->assertPathIs('/lock')
        ->assertNoJavaScriptErrors();
})->with([
    'My pull requests' => [fn (): array => ['internal:role=link[name="My pull requests"i]', '/']],
    'a repository\'s page' => [fn (): array => ['api', '/repositories/'.Repository::firstWhere('name', 'api')->id]],
]);

it('does not show earlier pages when going back after locking', function () {
    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests')
        ->navigate('/settings/security');
    clickOnce($page, 'internal:role=button[name="Lock now"i]')
        ->waitForText('Enter your PIN to continue.')
        ->back();

    // The page in history can't be read any more, so it's reloaded from the server, which shows the lock screen.
    $page->assertScript(<<<'JS'
        function () {
            return new Promise((resolve) => {
                const started = performance.now();
                const check = () => {
                    if (location.pathname === '/lock' || performance.now() - started > 5000) {
                        resolve(location.pathname);
                    } else {
                        setTimeout(check, 50);
                    }
                };

                check();
            });
        }
        JS, '/lock')
        ->assertSee('Enter your PIN to continue.')
        ->assertDontSee('App lock')
        ->assertNoJavaScriptErrors();
});

it('removes a forgotten PIN with a token for the connected GitHub account', function () {
    GithubAccount::current()->update(['github_id' => FakeGithub::USER_ID]);
    (new FakeGithub('octocat'))->fake();

    $page = visit('/');
    clickOnce($page, 'Forgot your PIN?')
        ->assertSee('Personal access token for @octocat')
        ->fill('#recovery-token', 'ghp_test');
    clickOnce($page, 'internal:role=button[name="Remove PIN and unlock"s]')
        ->waitForText('Your PIN was removed and the app lock is off.')
        ->assertPathIs('/settings/security')
        ->assertNoJavaScriptErrors();

    expect(app(AppSettings::class)->isAppLockEnabled())->toBeFalse();
});

it('stays locked when the token belongs to another GitHub account', function () {
    (new FakeGithub('hubot'))->fake();

    $page = visit('/');
    clickOnce($page, 'Forgot your PIN?')
        ->fill('#recovery-token', 'ghp_test');
    clickOnce($page, 'internal:role=button[name="Remove PIN and unlock"s]')
        ->waitForText("That isn't a working token for @octocat.")
        ->assertPathIs('/lock')
        ->assertValue('#recovery-token', '')
        ->assertScript('document.activeElement.id', 'recovery-token');
    clickOnce($page, 'internal:role=button[name="Back to PIN entry"s]')
        ->assertScript('document.activeElement.id', 'pin')
        ->assertNoJavaScriptErrors();

    expect(app(AppLock::class)->pinMatches('2468'))->toBeTrue();
});

it('fits in the smallest window', function () {
    $fits = 'document.documentElement.scrollHeight <= window.innerHeight';

    $page = visit('/')
        ->resize(960, 640)
        ->assertSee('Forgot your PIN?')
        ->assertScript($fits, true);
    clickOnce($page, 'internal:role=button[name="Forgot your PIN?"i]')
        ->assertSee('Back to PIN entry')
        ->assertScript($fits, true)
        ->assertNoJavaScriptErrors();
});

it('shows the lock screen as soon as you come back after it locked itself, and returns to the page you were on', function () {
    app(AppSettings::class)->set(AppSettings::APP_LOCK_AUTO_LOCK_MINUTES, 5);
    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests')
        ->navigate('/repositories')
        ->waitForText('Manage repositories');
    $this->travel(6)->minutes();
    // The browser's clock moves on too: it reports activity at most every 30 seconds, and the mouse may just have moved.
    $page->script('function () { const now = Date.now; Date.now = () => now() + 6 * 60 * 1000; }');

    $page->keys('#app', 'a');
    $page->waitForText('Enter your PIN to continue.')
        ->assertPathIs('/lock')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('Manage repositories')
        ->assertPathIs('/repositories')
        ->assertNoJavaScriptErrors();
});

it('waits with Touch ID until you look at the app', function () {
    $lock = Mockery::mock(AppLock::class, [app(AppSettings::class)])->makePartial();
    $lock->shouldReceive('biometricsAvailable')->andReturnTrue();
    $lock->shouldReceive('biometricsLabel')->andReturn('Touch ID');
    $lock->shouldReceive('verifyWithBiometrics')->once()->andReturnTrue();
    app()->instance(AppLock::class, $lock);

    $page = visit('/')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests')
        ->navigate('/settings/security');
    app(AppSettings::class)->set(AppSettings::APP_LOCK_USE_BIOMETRICS, true);
    // The window is behind another app when it locks.
    $page->script('function () { document.hasFocus = () => false; }');
    clickOnce($page, 'internal:role=button[name="Lock now"i]')
        ->waitForText('Enter your PIN to continue.')
        ->assertPathIs('/lock');
    $lock->shouldNotHaveReceived('verifyWithBiometrics');

    $page->script('function () { window.dispatchEvent(new Event("focus")); }');
    $page->waitForText('App lock')
        ->assertPathIs('/settings/security')
        ->assertNoJavaScriptErrors();
});

it('brings you back to the comment you were writing', function () {
    app(AppSettings::class)->set(AppSettings::ALLOW_REPLYING_TO_COMMENTS, true);
    trackedRepository('acme/api');
    (new FakeGithub)
        ->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting')])
        ->withFiles('acme/api', 101, [['filename' => 'config/limits.php', 'status' => 'added', 'patch' => "@@ -0,0 +1,2 @@\n+<?php\n+// sixty a minute"]])
        ->fake();
    syncFromGithub();

    $page = unlockedAt('/pull-requests/'.PullRequest::firstWhere('number', 101)->id)
        ->click('internal:role=tab[name="Files changed"i]')
        ->waitForText('// sixty a minute');
    clickOnce($page, '[data-path="config/limits.php"][data-line="2"] [data-gutter]');
    clickOnce($page, 'internal:role=button[name="Comment c"s]')
        ->fill('textarea[aria-label="Comment"]', 'Sixty for each');

    comeBackAndUnlock($page)
        ->waitForText('// sixty a minute')
        ->assertValue('textarea[aria-label="Comment"]', 'Sixty for each')
        ->assertNoJavaScriptErrors();
});

it('brings you back to the dialog you were writing in', function (Closure $open, string $textarea) {
    trackedRepository('acme/api');
    (new FakeGithub)->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting')])->fake();
    syncFromGithub();
    [$path, $button] = $open();

    $page = unlockedAt($path);
    clickOnce($page, $button)
        ->fill($textarea, 'Look closely at');

    comeBackAndUnlock($page)
        ->assertPresent('[role="dialog"]')
        ->assertValue($textarea, 'Look closely at')
        ->assertNoJavaScriptErrors();
})->with([
    'a review' => [fn (): array => [
        '/pull-requests/'.PullRequest::firstWhere('number', 101)->id, 'internal:role=button[name="Request changes"s]',
    ], '#review-body'],
    'the review prompt of a repository' => [fn (): array => [
        '/repositories/'.Repository::firstWhere('name', 'api')->id, 'internal:role=button[name="Review prompt"i]',
    ], '#repository-review-prompt'],
]);

it('keeps the settings you had not saved yet', function () {
    $page = unlockedAt('/settings/review')
        ->fill('#review-prompt', 'Look closely at');

    comeBackAndUnlock($page)
        ->assertPathIs('/settings/review')
        ->assertValue('#review-prompt', 'Look closely at');
    trackRequests($page);
    clickOnce($page, 'internal:role=button[name="Save"s]');
    waitForRequests($page);
    $page->assertNoJavaScriptErrors();

    expect(app(AppSettings::class)->reviewPrompt())->toBe('Look closely at');
});

it('says nothing on the lock screen about what you were doing', function () {
    $page = unlockedAt('/settings/notifications');
    clickOnce($page, '#desktop');
    clickOnce($page, 'internal:role=button[name="Save"s]')
        ->waitForText('Notification settings saved.');

    comeBackAfterItLocked($page)
        ->assertDontSee('Notification settings saved.')
        ->assertNoJavaScriptErrors();
});

it('lets you try your PIN again on time after the computer slept', function () {
    foreach (range(1, AppLock::PIN_ATTEMPTS_BEFORE_LOCKOUT) as $attempt) {
        app(AppLock::class)->attemptPin('1357');
    }

    $page = visit('/')
        ->assertSee('Too many wrong PINs. Try again in 5:00')
        ->assertDisabled('#pin');
    $this->travel(6)->minutes();
    // Asleep, the window's timers stood still while the clock went on.
    $page->script('function () { const now = Date.now; Date.now = () => now() + 6 * 60 * 1000; window.dispatchEvent(new Event("focus")); }');
    $page->assertDontSee('Too many wrong PINs.')
        ->fill('#pin', '2468');
    clickOnce($page, 'internal:role=button[name="Unlock"s]')
        ->waitForText('My pull requests')
        ->assertNoJavaScriptErrors();
});
