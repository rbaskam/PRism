<?php

use App\Models\PullRequest;
use App\Models\Repository;
use Tests\Browser\Support\FakeGithub;

/*
 * Every page has to work with each theme setting (see "Themes" in AGENTS.md). Each page is opened in light and dark
 * mode with a non-neutral accent colour, and must load without JavaScript errors. The tests after that check what
 * resources/css/app.css sets for every page: the colour of each theme class, the fixed colours, focus, the cursor and
 * the larger sizes of a very wide window.
 */

beforeEach(function () {
    onboardedAccount(['login' => 'octocat']);
    trackedRepository('acme/api');
    (new FakeGithub)
        ->withPullRequests('acme/api', [FakeGithub::pullRequest(101, 'Add rate limiting', FakeGithub::requestedFrom('octocat'))])
        ->withNotification('1', 'review_requested', 'acme/api', 101, 'Add rate limiting')
        ->fake();
    syncFromGithub();
});

dataset('pages', [
    'my pull requests' => fn (): string => '/',
    'repositories' => fn (): string => '/repositories',
    'a repository' => fn (): string => '/repositories/'.Repository::firstOrFail()->id,
    'a pull request' => fn (): string => '/pull-requests/'.PullRequest::firstOrFail()->id,
    'inbox' => fn (): string => '/inbox',
    'stats' => fn (): string => '/stats',
    'GitHub settings' => fn (): string => '/settings/github',
    'Claude settings' => fn (): string => '/settings/claude',
    'PR review settings' => fn (): string => '/settings/review',
    'notification settings' => fn (): string => '/settings/notifications',
    'security settings' => fn (): string => '/settings/security',
    'appearance settings' => fn (): string => '/settings/appearance',
    'about' => fn (): string => '/settings/about',
    'reconnect GitHub' => fn (): string => '/onboarding/github',
]);

it('renders the page in each mode with an accent colour', function (string $path, string $mode) {
    visit('/settings/appearance')
        ->click(ucfirst($mode))
        ->click('Violet')
        ->navigate($path)
        ->assertScript('document.documentElement.classList.contains("dark")', $mode === 'dark')
        ->assertScript('document.documentElement.dataset.accent', 'violet')
        ->assertNoJavaScriptErrors();
})->with('pages')->with(['light', 'dark']);

it('gives the theme classes the colour of their token in each mode with an accent colour', function (string $mode) {
    visit('/settings/appearance')
        ->click(ucfirst($mode))
        ->click('Violet')
        ->assertScript(<<<'JS'
            function () {
                const tokens = {
                    'bg-background': ['backgroundColor', '--background'],
                    'bg-primary': ['backgroundColor', '--primary'],
                    'text-primary-foreground': ['color', '--primary-foreground'],
                    'text-muted-foreground': ['color', '--muted-foreground'],
                    'bg-sidebar-accent': ['backgroundColor', '--sidebar-accent'],
                };
                const probe = document.body.appendChild(document.createElement('div'));
                const wrong = [];

                for (const [utility, [property, token]] of Object.entries(tokens)) {
                    probe.removeAttribute('style');
                    probe.className = utility;
                    const actual = getComputedStyle(probe)[property];

                    probe.className = '';
                    probe.style[property] = `hsl(var(${token}))`;
                    const expected = getComputedStyle(probe)[property];

                    if (actual !== expected) {
                        wrong.push(`${utility} is ${actual}, not ${expected}`);
                    }
                }

                probe.remove();

                return wrong.join('; ');
            }
            JS, '')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps the red of a status the same whatever the accent, with a lighter red in dark mode', function (string $mode, string $red) {
    visit('/settings/appearance')
        ->click(ucfirst($mode))
        ->click('Violet')
        ->navigate('/')
        ->assertSeeIn('[data-pull-request-row] [data-attention="awaiting"]', 'Awaiting your review')
        ->assertScript('getComputedStyle(document.querySelector(\'[data-pull-request-row] [data-attention="awaiting"]\')).color', $red)
        ->assertNoJavaScriptErrors();
})->with([
    'light' => ['light', 'rgb(153, 27, 27)'],
    'dark' => ['dark', 'rgb(252, 165, 165)'],
]);

it('shows keyboard focus in the accent colour from the first frame', function () {
    visit('/settings/appearance')
        ->click('Violet')
        ->assertScript(<<<'JS'
            function () {
                const accent = document.body.appendChild(document.createElement('span'));
                accent.style.color = 'hsl(var(--ring))';
                const field = document.body.appendChild(document.createElement('input'));
                field.className = 'transition-colors';
                // Read once before focusing, so a transition of the outline colour has a value to start from.
                getComputedStyle(field).outlineColor;
                field.focus();
                const focused = getComputedStyle(field);
                const result = `${focused.outlineStyle} ${focused.outlineColor === getComputedStyle(accent).color}`;
                field.remove();
                accent.remove();

                return result;
            }
            JS, 'solid true')
        ->assertNoJavaScriptErrors();
});

it('shows the hand cursor over buttons, but not disabled ones', function () {
    visit('/settings/appearance')
        ->assertScript(<<<'JS'
            function () {
                const button = document.body.appendChild(document.createElement('button'));
                const enabled = getComputedStyle(button).cursor;
                button.disabled = true;
                const disabled = getComputedStyle(button).cursor;
                button.remove();

                return `${enabled} ${disabled}`;
            }
            JS, 'pointer default')
        ->assertNoJavaScriptErrors();
});

it('draws the app larger in a very wide window, and at its usual size up to the width of a full HD monitor', function (int $width, string $rootSize) {
    visit('/')
        ->resize($width, 1080)
        ->assertScript('getComputedStyle(document.documentElement).fontSize', $rootSize)
        ->assertNoJavaScriptErrors();
})->with([
    'the smallest window' => [960, '16px'],
    'a laptop' => [1512, '16px'],
    'a full HD monitor' => [1920, '16px'],
    'just below the first step' => [2099, '16px'],
    'the first step' => [2100, '17px'],
    'just below the second step' => [2399, '17px'],
    'a 27-inch monitor' => [2560, '18px'],
]);

it('enlarges every text on the page by the same amount in a very wide window', function (string $path) {
    $page = visit($path)->resize(1512, 949);

    $page->script(<<<'JS'
        async () => {
            // The page is drawn a moment after the document has loaded, once its component has arrived.
            for (let waited = 0; document.querySelector('#app > *') === null && waited < 5000; waited += 25) {
                await new Promise((resolve) => setTimeout(resolve, 25));
            }

            window.textSizesOnALaptop = [...document.querySelectorAll('#app *')].map((element) => [element, parseFloat(getComputedStyle(element).fontSize)]);
        }
        JS);

    $page->resize(2560, 1440)
        ->assertScript('getComputedStyle(document.documentElement).fontSize', '18px')
        ->assertScript('window.textSizesOnALaptop.length > 50')
        ->assertScript(<<<'JS'
            function () {
                return window.textSizesOnALaptop
                    .filter(([element]) => element.isConnected)
                    .filter(([element, size]) => Math.abs(parseFloat(getComputedStyle(element).fontSize) - size * 1.125) > 0.01)
                    .map(([element, size]) => `${element.tagName.toLowerCase()}.${element.getAttribute('class')} was ${size}px, is ${getComputedStyle(element).fontSize}`)
                    .slice(0, 5)
                    .join('; ');
            }
            JS, '')
        ->assertNoJavaScriptErrors();
})->with('pages');
