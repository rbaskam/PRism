<laravel-boost-guidelines>
=== .ai/prism rules ===

# PRism project rules

PRism is an open-source desktop app (NativePHP Desktop on macOS and Windows) for reviewing GitHub pull requests across many repositories with Claude Code. It's a Laravel 13 + Inertia v3 + Vue 3 app. Use the `nativephp-desktop` skill for anything touching the desktop runtime, and the `shipping-changes` skill when finishing a change.

## Never add secrets, tokens or personal data

This applies to every file, test, fixture and doc, every commit message, pull request, issue and changelog entry, and anything you paste into logs or screenshots.

- Never add a real secret, even temporarily or "just for testing". That means:
  - GitHub tokens (`ghp_…`, `gho_…`, `ghu_…`, `ghs_…`, `ghr_…`, `github_pat_…`)
  - Claude credentials: Anthropic API keys (`sk-ant-…`) and Claude Code OAuth tokens (from `claude setup-token` or `claude login`)
  - the app lock PIN and `APP_KEY`
  - passwords and SSH or deploy keys
  - code-signing certificates and their passwords (`CSC_LINK`, `CSC_KEY_PASSWORD`) and Apple ID credentials
  - any other key or credential

  Secrets belong only in the user's local `.env`, the app's encrypted settings or GitHub Actions secrets.
- Never commit local state: `.env` files, databases (`*.sqlite`), logs, anything under `storage/`, browser test screenshots and traces, local agent worktrees (`.claude/worktrees/`) or `settings.local.json`. Check `git status` and `git diff --staged` before every commit.
- Never copy real data into the repository or onto GitHub. That means no real people's names, GitHub logins, email addresses, organisation or company names, private repository names, pull request titles, or anything else from the user's GitHub account, desktop database or logs. The project's own identity (`rbaskam/PRism`) is the only exception.
- Tests and fixtures use made-up data:
  - `octocat` for the connected GitHub user, and other invented logins for other people
  - `acme/…` for organisations, teams and repositories
  - `example.com` for URLs and emails
  - obviously fake secrets such as `ghp_test` or `sk-ant-test`
  - `fake()` for anything else
- When you debug with the user's real data, keep the details in the conversation. In commits, pull requests and the changelog describe it generically, e.g. "a pull request requested through a team" rather than the team or repository name.
- If a secret or personal data is ever committed or pushed, tell the user straight away so they can revoke or replace it. Deleting the commit afterwards does not make it safe.

## Every change goes through a pull request

- Never commit directly to `main`. Create a branch named after the change (`feat/…`, `fix/…`, `chore/…`, `docs/…`).
- Use Conventional Commit messages and PR titles, e.g. `feat: highlight lines and ask Claude`, `fix: keep flash messages during polls`.
- Open the pull request with `gh pr create` once the checks below pass locally. `main` only accepts pull requests whose CI checks pass, and merging releases automatically.

## Always update CHANGELOG.md

- Add every user-facing change under `## [Unreleased]` in `CHANGELOG.md`, in the right section: `### Added`, `### Changed`, `### Deprecated`, `### Removed`, `### Fixed` or `### Security`. Write entries for users, not developers: say what changed for them.
- Mark breaking changes with `BREAKING:` at the start of the entry.
- The section decides the next version: `### Removed` or `BREAKING` bumps major, `### Added`/`### Changed`/`### Deprecated` bump minor, anything else bumps patch.
- Never edit released version sections, never bump versions by hand, and never create tags: the release workflow does all of that when the pull request is merged.
- A pull request without user-facing changes (CI, refactors, tests) is labelled `skip-changelog` instead.

## Every change has tests, and coverage stays at 80% or more

- Every behaviour change or new feature comes with tests in the same pull request: Pest feature tests for backend code, unit tests for pure logic, and browser tests for pages. Only copy, styling and layout-only changes may go without, and their pull request is labelled `skip-tests`.
- The "Tests included" check fails a pull request that changes `app`, `bootstrap`, `config`, `database`, `routes`, `resources/js` or `resources/views` without changing anything under `tests/`.
- CI runs the unit and feature tests with `--coverage --min=80`: the PHP check fails if they cover less than 80% of the lines in `app/`. Never lower the threshold, and never exclude code from coverage to pass it; add tests instead. Measure it locally with PCOV or Xdebug: `php artisan test --testsuite=Unit,Feature --coverage --min=80`.

## Checks that must pass (CI runs them on every pull request)

- `vendor/bin/pint --test` (run `vendor/bin/pint` to fix)
- `vendor/bin/phpstan analyse --memory-limit=1G` (Larastan, level 6)
- `php artisan test --compact --testsuite=Unit,Feature` (CI adds `--coverage --min=80`)
- `npx eslint .`, `npm run lint:design`, `npx prettier --check resources/`, `npx vue-tsc --noEmit`, `npm run build`
- `vendor/bin/pest --testsuite=Browser --parallel` after `npm run build` (install the browser once with `npx playwright install chromium`). CI runs the browser tests in two time-balanced shards.
- CI also checks that `CHANGELOG.md` changed (or the pull request is labelled `skip-changelog`) and that code changes come with tests (or it is labelled `skip-tests`).

## Issues, pull requests and security reports

- PRism is open source. Contributors use their own AI agents and credentials; CI never runs an AI model. [CONTRIBUTING.md](CONTRIBUTING.md) is the guide for people; these rules are the same for agents.
- Issues use the templates in `.github/ISSUE_TEMPLATE` and start labelled `needs-triage`. Pull requests use `.github/pull_request_template.md`: fill in what changed, how it was tested, and the checklist.
- Security problems are reported privately (see [SECURITY.md](SECURITY.md)), never in a public issue, pull request or commit message. If you find one while working, tell the user instead of describing it publicly.

## Browser tests

- Every page has browser tests in `tests/Browser` (Pest 4's browser plugin driving Playwright). When you add or change a page, add or update its browser test, and add a new page to the `pages` dataset in `tests/Browser/ThemeTest.php` so it is checked in light and dark mode with an accent colour. The CI shard timings in `tests/.pest/shards.json` are kept per test file. Refresh them with `vendor/bin/pest --testsuite=Browser --update-shards` only when you add a new browser test file, and leave them alone otherwise: every refresh conflicts with other open pull requests.
- Never call the real GitHub API. Describe what GitHub should return with `Tests\Browser\Support\FakeGithub`, then call `syncFromGithub()` so the data arrives the way it does in the app. `BrowserTestCase` blocks other HTTP requests, fakes processes and hides the `claude`, `gh` and `git` commands, so pages behave the same on every machine.
- Use made-up data only (see "Never add secrets, tokens or personal data").
- Click with a CSS selector or a role selector such as `internal:role=button[name="Save (2)"s]` whenever a button's text includes a count, an icon label or other text: a plain-text click only matches an element whose whole text is exactly that text.
- Click with `clickOnce($page, '…')` whenever the click changes something: it toggles, submits, opens or closes a dialog or menu, or disables, removes or navigates away from what it clicked. It takes the same selectors as `->click()` and returns the page. The page's own `->click()` retries with a one-second limit per try, so on a slow CI runner a click can be sent twice, undoing a toggle or timing out on a target that is gone. Keep `->click()` for clicks that are safe to repeat, such as choosing a tab.
- After an action that sends a request (saving, marking as read…), wait for it before navigating away or checking the database: call `trackRequests($page)` before the action and `waitForRequests($page)` after it, or wait for text only the response shows, such as a flash message. Navigating straight away can cancel a request the browser hasn't sent yet, which makes the test flaky.
- Playwright is pinned to the version `pestphp/pest-plugin-browser` supports (`PLAYWRIGHT_VERSION` in its `PlaywrightNpmServer`). With a newer Playwright, waiting for a missing element hangs forever instead of failing after 10 seconds, so only upgrade Playwright together with the plugin.

## Product rules

- Never write to GitHub on the user's behalf without an explicit action in the UI, and only when the matching setting in Settings → PR review allows it (posting findings, replying to comments, pushing code changes).
- Claude Code runs headless with read-only tools for reviews and questions. Code changes happen only in worktrees under `storage/app/worktrees`, never in the user's own checkout, and are pushed only after the user approves the diff.
- Never run `claude`, `gh` or `git` inside an HTTP request: the desktop app's PHP server handles one request at a time. Dispatch a queued job (long AI work goes on the `reviews` queue).
- Secrets (GitHub token, Claude credentials, PIN) are stored encrypted or hashed; never log or return them.
- The app version comes from `NATIVEPHP_APP_VERSION`, which release builds set from the git tag.

## Themes: every UI change must work in all of them

- Users choose a mode (Light, Dark or System) and an accent colour (Neutral, Blue, Green, Violet, Rose or Orange) in Settings → Appearance. `resources/js/composables/useAppearance.ts` saves both in `localStorage` (`appearance`, `accent`) and applies them to `<html>`: the `dark` class for dark mode, and `data-accent="…"` for every accent except Neutral.
- The colour tokens live in `resources/css/app.css`: `:root` for light, `.dark` for dark, then a `[data-accent='…']` and `.dark[data-accent='…']` pair per accent that overrides `--primary`, `--primary-foreground`, `--ring` and the sidebar's primary, accent and ring tokens.
- Build app chrome and interactive elements from the semantic Tailwind colours (`bg-background`, `text-foreground`, `bg-muted`, `text-muted-foreground`, `border-border`, `bg-primary`, `text-primary-foreground`, `ring-ring`, `bg-sidebar-accent`, …) so they follow the mode and the accent. Never hard-code `black`, `white`, `gray-*`, `neutral-*`, `zinc-*` or a brand colour on buttons, links, switches, selected items or focus states, or the accent stops applying to them.
- Use fixed colours only where the colour carries meaning that must not change with the accent: status and severity, CI results, diff lines, GitHub label colours. Give each one a `dark:` variant in the existing style, e.g. `border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200`. Prefer the `Badge` variants (`success`, `danger`, `warning`, `info`, `muted`) and the shared styles in `resources/js/lib/pull-requests.ts` and `resources/js/components/pull-request/utils.ts` over new combinations.
- A new colour token goes in both `:root` and `.dark`, and in every `[data-accent]` block if it should follow the accent. It also gets a `--color-…` line in the `@theme` block at the top of `app.css`, which is what gives it Tailwind utilities (`bg-…`, `text-…`, `border-…`). A new accent needs the `Accent` type in `useAppearance.ts`, a swatch in `resources/js/components/AccentPicker.vue`, and both its light and dark blocks in `app.css`.
- Before finishing a UI change, check it in light mode, in dark mode and with at least one accent other than Neutral. Text must stay readable, nothing may disappear into its background, and focus rings, primary buttons, switches and selected items must take the accent colour. Say in the pull request if you couldn't check it visually.
- An accent's `--primary` keeps at least 4.5:1 contrast with its `--primary-foreground` (button text) and 3:1 with the page background (focus rings, switches), in both modes. Every other token that carries text keeps 4.5:1 with what it sits on. `npm run lint:design` checks this for each mode and accent (`.github/scripts/check-contrast.mjs`); a new token that carries text gets a line there. It only sees whole tokens, so never dim text on an accent fill with an opacity (`text-primary-foreground/70`): only the full colour keeps 4.5:1 with every accent. Dark-mode accents use a lighter `--primary` with dark text, like Blue and Green.

## Design conventions: keep the app consistent

- `npm run lint:design` (`.github/scripts/check-design-rules.mjs`, run in CI) checks the colour, focus and text size rules below and in "Themes": no neutral palette, black or white on app chrome, `text-white` only on a meaningful fill, no `bg-foreground`/`text-background` selected states, `dark:` variants for pale tints and dark text, no `outline-hidden` or `outline-none` without another focus style, and no text size or line height in px. A deliberate exception goes in its `ALLOWED` list with the reason.
- Tailwind 4 is set up in `resources/css/app.css`; there is no `tailwind.config.js`. The app was drawn with Tailwind 3, so `app.css` sets a few Tailwind 4 defaults back, each with a comment saying why:
  - The fixed colours (`red-500`, `amber-50`, …) are Tailwind 3's palette, in `resources/css/palette.css`.
  - `space-y-*` and `divide-y` put the gap or the line above every child after the first.
  - The line height of `text-xs` to `text-4xl` is a length, so a child with its own font size keeps it.
  - Borders take the border token, buttons show the hand cursor, and the focus outline has the accent colour before it appears.

  Don't remove one of these without comparing every page in light and dark mode. In new markup, prefer `flex` or `grid` with `gap-*` to `space-y-*`.
- Every page must work at the desktop window's minimum width of 960px, which leaves about 700px beside the sidebar:
  - Flex children that hold text get `min-w-0`.
  - A title beside an action group gets a real basis (`grow basis-96`), so the actions wrap below it instead of squeezing it.
  - A row that can't wrap scrolls sideways and fades at the edge that hides content (see the pull request tabs).
  - Breakpoints are based on the window, not the content area. Pick `xl:` rather than `sm:` when hiding secondary details beside the sidebar.
- A very wide window is drawn larger, because a large monitor sits further away than a laptop screen. `app.css` raises the root font size by a sixteenth from 2100px wide and by an eighth from 2400px. Windows up to 1920px wide keep the drawn sizes.
  - Write every size in rem so it grows with the rest. Tailwind's own scale (`text-xs`, `p-4`, `size-4`, `max-w-6xl`) already is. An arbitrary size is `text-[0.625rem]`, never `text-[10px]`.
  - Pixels are for lines that should stay thin: borders, rings, dividers and 2px or 3px accents.
  - A size worked out in script is in rem too (see the placeholder in `DiffFile.vue`).
  - Check a layout change at 2560px wide as well as at 960px.
- Selected and active states take the accent: `bg-primary`/`text-primary-foreground` for a filled state, or `border-primary ring-1 ring-primary bg-primary/5` for a selected card. Never use `bg-foreground`/`text-background` or a fixed colour for "selected".
- Filter chips use `filterChipClass()` from `resources/js/lib/utils.ts`. Don't style a new chip by hand.
- Use the shared pieces before writing new markup:
  - `SeverityBadge` for finding severities (Critical is solid, so it stands apart from High).
  - `Badge` variants for statuses.
  - `EmptyState` for empty lists.
  - `MarkdownText` for anything Claude writes (summaries, finding bodies, answers), never plain text.
- An empty list says why it's empty. When filters hide everything, say so and offer to clear them. When there's nothing at all, show the page's own empty state, not empty filters.
- Every interactive element shows keyboard focus in the accent colour. Use `focus-visible:ring-2 focus-visible:ring-ring`, or leave the global `:focus-visible` outline in `app.css` in place. Never remove a focus style without replacing it.
- Icon-only buttons need an `aria-label`, and a `title` when a tooltip helps. Meaning shown only by a dot or a colour needs `sr-only` text: `aria-label` on a plain `span` is not read out. Error messages use `role="alert"`.
- Rows of the same kind look the same everywhere: thread, question and finding cards under diff lines share one header layout (chevron, title that truncates, actions on the right that wrap below when narrow).
- A pull request row has one filled badge for where the pull request stands. The facts beside it (how the review was requested, new commits, a snooze, passing or running checks) use `Badge variant="plain"`: an icon and text with no box. Fill a badge only for a status or a problem, such as failing checks, conflicts and finding severities, so those are what stands out in a long list.

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

</laravel-boost-guidelines>
