<?php

use App\Events\PageRequested;
use App\Jobs\PollNotifications;
use App\Jobs\SyncGithub;
use App\Models\GithubAccount;
use App\Models\Repository;
use App\Services\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Support\GuessLocator;
use Tests\BrowserTestCase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(BrowserTestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Browser');

/*
 * Pages load their GitHub data through deferred props and polls, so give them longer than the default five seconds.
 */
pest()->browser()->timeout(10000);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Connect a GitHub account and finish onboarding, as a returning user of the app would have.
 *
 * @param  array<string, mixed>  $attributes
 */
function onboardedAccount(array $attributes = []): GithubAccount
{
    app(AppSettings::class)->set(AppSettings::ONBOARDING_COMPLETED_AT, now()->toIso8601String());

    return GithubAccount::factory()->create($attributes);
}

/**
 * Leave the files the desktop shell's updater writes once it has downloaded a release, and point the app at them.
 * Without a file name the updater's folder is there, with nothing downloaded. Delete the returned folder after the
 * test (`File::deleteDirectory()`).
 *
 * @return string the folder that holds everything this made
 */
function downloadedUpdate(?string $fileName = 'PRism-0.2.0-arm64.zip'): string
{
    $folder = sys_get_temp_dir().'/prism-updates-'.bin2hex(random_bytes(6));
    $pending = $folder.'/cache/prism-updater/pending';

    File::ensureDirectoryExists($pending);
    File::put($folder.'/app-update.yml', "owner: acme\nrepo: prism\nprovider: github\nupdaterCacheDirName: prism-updater\n");

    if ($fileName !== null) {
        File::put($pending.'/'.$fileName, 'the downloaded release');
        File::put($pending.'/update-info.json', json_encode(['fileName' => $fileName, 'sha512' => 'checksum', 'isAdminRightsRequired' => false]));
    }

    config(['prism.updates.settings_path' => $folder.'/app-update.yml', 'prism.updates.cache_path' => $folder.'/cache']);

    return $folder;
}

/**
 * Build a pull request node shaped like GitHub's GraphQL API response.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function githubPullRequestNode(array $overrides = []): array
{
    $number = $overrides['number'] ?? 1;

    return array_replace([
        'id' => "PR_node_{$number}",
        'number' => $number,
        'title' => "Pull request {$number}",
        'url' => "https://github.com/acme/app/pull/{$number}",
        'state' => 'OPEN',
        'isDraft' => false,
        'createdAt' => '2026-10-01T10:00:00Z',
        'updatedAt' => '2026-10-02T10:00:00Z',
        'closedAt' => null,
        'mergedAt' => null,
        'additions' => 10,
        'deletions' => 2,
        'changedFiles' => 1,
        'headRefName' => 'feature/thing',
        'baseRefName' => 'main',
        'headRefOid' => 'headsha',
        'isCrossRepository' => false,
        'headRepository' => ['nameWithOwner' => 'acme/app'],
        'maintainerCanModify' => false,
        'mergeable' => 'MERGEABLE',
        'reviewDecision' => 'REVIEW_REQUIRED',
        'author' => ['login' => 'someone-else', 'avatarUrl' => 'https://avatars.githubusercontent.com/u/2'],
        'assignees' => ['nodes' => []],
        'labels' => ['nodes' => []],
        'comments' => ['totalCount' => 0],
        'reviewRequests' => ['nodes' => []],
        'reviewRequestedEvents' => ['nodes' => []],
        'latestOpinionatedReviews' => ['nodes' => []],
        'latestReviews' => ['nodes' => []],
        'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['state' => 'SUCCESS']]]]],
    ], $overrides);
}

/**
 * Wrap pull request nodes in the GraphQL response for a repository's open pull requests.
 *
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, mixed>
 */
function githubOpenPullRequestsResponse(array $nodes): array
{
    return ['data' => ['repository' => ['pullRequests' => [
        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        'nodes' => $nodes,
    ]]]];
}

/**
 * Sync the connected account, tracked repositories and notifications from GitHub (a FakeGithub in browser tests),
 * as the scheduler and the Sync button do in the app.
 */
function syncFromGithub(): void
{
    SyncGithub::dispatchSync();
    PollNotifications::dispatchSync();
}

/**
 * Track a repository by its "owner/name", as if the user picked it in Settings → GitHub.
 *
 * @param  array<string, mixed>  $attributes
 */
function trackedRepository(string $fullName, array $attributes = []): Repository
{
    [$owner, $name] = explode('/', $fullName);

    return Repository::factory()->create(['owner' => $owner, 'name' => $name, 'full_name' => $fullName, ...$attributes]);
}

/**
 * Open a page the way the desktop app does: with window.Native, which tells it what happens outside the window.
 */
function visitInDesktopApp(string $path): AwaitableWebpage
{
    $page = visit('/');
    $page->page()->context()->addInitScript('window.Native = { on: (event, callback) => ((window.__desktopEvents ??= {})[event] = callback) };');

    return $page->navigate($path);
}

/**
 * Click a desktop notification about something at this path of the app. The desktop app then tells the open window to
 * go there.
 */
function clickNotification(AwaitableWebpage $page, string $path): AwaitableWebpage
{
    $page->script(sprintf('() => window.__desktopEvents[%s](%s)', json_encode(PageRequested::class), json_encode(new PageRequested($path))));

    return $page;
}

/**
 * Count what the page has asked the server for and not yet had answered, for waitForRequests(): its fetch and XHR
 * requests, and the visits Inertia has started. A visit counts from the moment it starts, because its request can
 * leave a moment later (the HTTP client reads the XSRF cookie first), which is after the click that caused it has
 * returned. Call it once the page has loaded and before the action that sends the requests.
 *
 * Only what starts after this call is counted. A visit already under way, e.g. the page still loading its own data,
 * is left out when it finishes. Counting its end without its start would take the count below zero for good, and
 * waitForRequests() would then wait until a later request happened to bring it back.
 */
function trackRequests(PendingAwaitablePage|AwaitableWebpage $page): void
{
    $page->script(<<<'JS'
        function () {
            window.__pendingRequests = 0;
            const originalFetch = window.fetch;
            window.fetch = (...args) => {
                window.__pendingRequests++;
                return originalFetch(...args).finally(() => window.__pendingRequests--);
            };
            const originalSend = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.send = function (...args) {
                window.__pendingRequests++;
                this.addEventListener('loadend', () => window.__pendingRequests--, { once: true });
                return originalSend.apply(this, args);
            };
            const visits = new WeakSet();
            document.addEventListener('inertia:start', (event) => {
                visits.add(event.detail.visit);
                window.__pendingRequests++;
            });
            document.addEventListener('inertia:finish', (event) => {
                if (visits.delete(event.detail.visit)) {
                    window.__pendingRequests--;
                }
            });
        }
        JS);
}

/**
 * Wait until every request counted by trackRequests() has been answered, e.g. after clicking a button that saves
 * something and before navigating away or checking the database. Navigating straight away can cancel a request
 * the browser hasn't sent yet.
 *
 * It gives up after ten seconds, the limit the other browser assertions have, so a count that never returns to zero
 * fails the test and says so instead of holding it up.
 */
function waitForRequests(PendingAwaitablePage|AwaitableWebpage $page): void
{
    $page->script(<<<'JS'
        function () {
            return new Promise((resolve, reject) => {
                const started = performance.now();
                const check = () => {
                    if (window.__pendingRequests === 0) {
                        resolve(true);
                    } else if (performance.now() - started > 10000) {
                        reject(new Error(`waitForRequests() gave up after 10 seconds: the count of unanswered requests is ${window.__pendingRequests}, not 0.`));
                    } else {
                        setTimeout(check, 25);
                    }
                };

                check();
            });
        }
        JS);
}

/**
 * Click the element matching the selector exactly once, and return the page to carry on with. It finds the element
 * the same way as the page's own click(): a CSS or role selector, an id or name, or else the element's whole text.
 *
 * Use it for every click that changes something: toggling, submitting, opening or closing a dialog or menu, or one
 * that disables, removes or navigates away from what it clicked. The page's own click() retries with a one-second
 * limit per try, so on a slow machine a click that lands just after that limit is sent again. The second click then
 * undoes a toggle, submits twice, or waits for a target that is gone until the test times out. Playwright still
 * waits for the element and only clicks again when nothing received the first click.
 *
 * @template TPage of PendingAwaitablePage|AwaitableWebpage
 *
 * @param  TPage  $page
 * @return TPage
 */
function clickOnce(PendingAwaitablePage|AwaitableWebpage $page, string $selector): PendingAwaitablePage|AwaitableWebpage
{
    (new GuessLocator($page->page()))->for($selector)->click();

    return $page;
}

/**
 * JavaScript that lists what doesn't fit sideways in the elements matching the selector, e.g. a dialog, a card or a
 * row that shows a name too long for it:
 *
 * - content that sticks out of the element,
 * - text that runs out of its own box, e.g. under the buttons beside it,
 * - a box that scrolls sideways, or cuts its content off without an ellipsis.
 *
 * An empty list means every long name wraps or is cut short with "…". It waits for animations to end first, since a
 * dialog grows as it opens. Give the selectors of boxes that are meant to scroll sideways, such as a diff, in
 * $scrollers: they and what they hold are left out.
 *
 * @param  list<string>  $scrollers
 */
function overflowingSideways(string $selector, array $scrollers = []): string
{
    $selector = json_encode($selector);
    $scrollers = json_encode($scrollers);

    return <<<JS
        async () => {
            await Promise.all(
                document
                    .getAnimations()
                    .filter((animation) => Number.isFinite(animation.effect?.getComputedTiming().endTime))
                    .map((animation) => animation.finished.catch(() => {})),
            );

            const scrollers = {$scrollers};
            const problems = [];
            const describe = (element) => {
                const classes = (element.getAttribute('class') ?? '').split(/\s+/).filter(Boolean).slice(0, 4).join('.');
                const text = element.textContent.trim().replace(/\s+/g, ' ').slice(0, 40);

                return `<\${element.tagName.toLowerCase()}\${classes ? '.' + classes : ''}> "\${text}"`;
            };
            const clipsSideways = (element) => getComputedStyle(element).overflowX !== 'visible';

            for (const container of document.querySelectorAll({$selector})) {
                const frame = container.getBoundingClientRect();
                const runningOut = [];

                for (const element of [container, ...container.querySelectorAll('*')]) {
                    const box = element.getBoundingClientRect();

                    if (box.width <= 1 || box.height <= 1 || element.closest('svg') || scrollers.some((scroller) => element.closest(scroller))) {
                        continue;
                    }

                    const style = getComputedStyle(element);
                    const extra = element.scrollWidth - element.clientWidth;

                    if (extra > 1 && style.display !== 'inline') {
                        if (style.overflowX === 'visible') {
                            if (element.textContent.trim() !== '') {
                                runningOut.push(element);
                            }
                        } else if (style.overflowX === 'auto' || style.overflowX === 'scroll') {
                            problems.push(`scrolls sideways: \${describe(element)}`);
                        } else if (style.textOverflow !== 'ellipsis') {
                            problems.push(`is cut off without an ellipsis: \${describe(element)}`);
                        }
                    }

                    let clipped = false;

                    for (let ancestor = element.parentElement; ancestor && ancestor !== container && container.contains(ancestor); ancestor = ancestor.parentElement) {
                        clipped ||= clipsSideways(ancestor);
                    }

                    if (element !== container && !clipped && (box.right > frame.right + 1 || box.left < frame.left - 1)) {
                        problems.push(`sticks out: \${describe(element)}`);
                    }
                }

                // Every box around text that runs out reports it too, so only the innermost one is listed.
                for (const element of runningOut) {
                    if (!runningOut.some((other) => other !== element && element.contains(other))) {
                        problems.push(`runs out of its box: \${describe(element)}`);
                    }
                }
            }

            return problems;
        }
        JS;
}
