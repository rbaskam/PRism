<?php

use App\Models\PullRequest;
use App\Models\Repository;
use Tests\Browser\Support\FakeGithub;

/*
 * Every page has to work with each theme setting (see "Themes" in AGENTS.md). Each page is opened in light and dark
 * mode with a non-neutral accent colour, and must load without JavaScript errors. The tests after that check what
 * resources/css/app.css sets for every page: the colour of each theme class, the fixed colours, focus and the cursor.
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
        ->assertScript(<<<'JS'
            function () {
                const count = document.querySelector('button[title="Show only: awaiting your review"] .tabular-nums');

                return `${count.textContent.trim()} ${getComputedStyle(count).color}`;
            }
            JS, "1 {$red}")
        ->assertNoJavaScriptErrors();
})->with([
    'light' => ['light', 'rgb(220, 38, 38)'],
    'dark' => ['dark', 'rgb(248, 113, 113)'],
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
