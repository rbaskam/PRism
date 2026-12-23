---
name: nativephp-desktop
description: "Use when working with NativePHP Desktop v2 (nativephp/desktop, namespace Native\\Desktop) in this app: NativeAppServiceProvider, Window, Notification, Shell, MenuBar, Dock, Settings, queue_workers and the scheduler inside the Electron runtime, running external CLIs (claude, gh) from queued jobs, PATH/env/database/storage differences between `php artisan serve` and the desktop app, native:run / native:migrate / native:build, and testing native calls with fakes or Http::fake()."
---

# NativePHP Desktop v2 (nativephp/desktop 2.5.0)

Verified against `vendor/nativephp/desktop`. The namespace is `Native\Desktop\…`; the v1 `Native\Laravel\…` classes no longer exist. Facades live in `Native\Desktop\Facades\*`.

**How it works:** Electron starts an Express API, then runs `php -S 127.0.0.1:{8100-9000}` with a static PHP of the same major.minor as your CLI PHP. NativePHP downloads it from `bin.nativephp.com` the first time the app is run or built, checks its sha256 and keeps it in `nativephp/binaries` (gitignored). Then it POSTs `/_native/api/booted`, which calls `App\Providers\NativeAppServiceProvider::boot()`. Each facade call (`Window`, `Notification`, …) is an HTTP request through `Native\Desktop\Client\Client`, which uses Laravel `Http` with base URL `config('nativephp-internal.api_url')`. Electron sends events back as POST `/_native/api/events`, and `DispatchEventFromAppController` dispatches them as `new $event(...$payload)` (named args). It only builds classes that implement `Native\Desktop\Events\Contracts\DispatchableFromNative`, as every NativePHP event does, and answers 403 for anything else.

**Signed events:** when Electron finds an `APP_KEY` in the app's `.env`, it signs every event with it and sets `NATIVEPHP_EVENTS_SIGNED=1`, and PHP then refuses events whose signature doesn't match the key the app encrypts with (`Native\Desktop\Support\NativeEventSignature`). That holds under `native:run`. An installed copy of PRism encrypts with its own installation key instead of the build's key, so the two could never match: `cleanup_env_keys` in `config/nativephp.php` removes `APP_KEY` from the built app, the shell then doesn't sign, and events are accepted on the shared secret as before. Never ship an `APP_KEY` in the build, or every event (a click on a desktop notification, for one) is refused, and only in the installed app.

## 1. Dev, runtime detection, database

```bash
composer native:dev            # concurrently: php artisan native:run + npm run dev
php artisan native:run         # Electron dev app (APP_ENV=local, APP_DEBUG=true forced)
php artisan native:migrate     # migrate the NativePHP sqlite DB (also native:migrate:fresh, native:seed, native:db:wipe)
```

- **Detect the runtime** with `config('nativephp-internal.running')`, which reads env `NATIVEPHP_RUNNING=true`. Electron sets it for the PHP server, queue workers and the scheduler. It is unset under `php artisan serve`, in tests, and for artisan run from a terminal.
- **Electron env wins over `.env`** (dotenv is immutable). Dev gets `APP_ENV=local`/`APP_DEBUG=true`, a built app gets `production`/`false`. Electron also sets `LARAVEL_STORAGE_PATH`, `NATIVEPHP_STORAGE_PATH`, `NATIVEPHP_DATABASE_PATH`, `NATIVEPHP_API_URL` and `NATIVEPHP_SECRET`. The `NATIVEPHP_*_PATH` vars are registered as disks: `user_home`, `app_data`, `user_data`, `desktop`, `documents`, `downloads`, …
- **What `NativeServiceProvider` forces when running:**
  - `database.default = 'nativephp'` (sqlite, WAL, busy_timeout 5000). `DB_CONNECTION` is ignored.
  - `queue.default = 'database'`, with `queue.connections.database.connection`, `queue.failed.database` and `queue.batching.database` all set to `'nativephp'`.
  - `session.driver = 'file'`.
  - The `PreventRegularBrowserAccess` middleware returns 403 to a normal browser.
- **DB file:** in dev (`app.debug`) it is `database/nativephp.sqlite`. In production it is `{userData}/database/database.sqlite`. Storage is `{userData}/storage`, so logs are in `{userData}/storage/logs`.
- **userData location:** `~/Library/Application Support/{Str::slug(APP_NAME)}` (with a `-dev` suffix under native:run), or `%APPDATA%\{slug}` on Windows. Changing `APP_NAME` starts a new, empty data dir.
- **Migrations:**
  - Dev: they auto-run only when `database/nativephp.sqlite` doesn't exist yet. After that, run `php artisan native:migrate` yourself.
  - Production: Electron runs `artisan migrate --force` at launch only when the app version (`nativephp.version` / `NATIVEPHP_APP_VERSION`) differs from the last migrated one. **Bump the version every release.**
  - Production also runs `artisan optimize` on every launch, so config is cached and `env()` outside `config/` returns null.

## 2. Windows

```php
use Native\Desktop\Facades\Window;

Window::open('main')             // PendingOpenWindow; the POST happens in __destruct (end of statement)
    ->title('PRism')
    ->route('dashboard')         // or ->url($absoluteUrl); default url('/')
    ->width(1200)->height(800)   // default 400x400
    ->minWidth(900)->minHeight(600)
    ->titleBarHiddenInset()      // titleBarStyle('hiddenInset'); also titleBarHidden(), trafficLightPosition($x, $y)
    ->rememberState()            // persists size/position per id
    ->hideMenu();                // auto-hide menu bar (Windows/Linux)
```

- **Other builder methods:** `resizable()`, `alwaysOnTop()`, `frameless()`, `showDevTools(false)` (defaults to `app.debug`), `backgroundColor()`, `preventLeaveDomain()`, `suppressNewWindows()`, `webPreferences([...])`.
- **Existing id:** `Window::open($id)` on an id that is already open only does `show()` and `focus()`; the URL is ignored. To navigate, use `Window::get('main')->route('reviews.show', $review)`. That loads the page from scratch and throws away what the user is writing, which is only kept in memory. So when the window is already open, dispatch `App\Events\PageRequested` instead: the page then visits the URL itself (`resources/js/lib/desktop.ts`). On a non-pending `Window`, `title()`, `url()`, `route()`, `closable()` and `zoomFactor()` POST immediately.
- **Manager methods:** `Window::close($id)`, `hide`, `show`, `maximize`, `minimize`, `reload`, `resize($w, $h, $id)`, `current()`, `all()`.
- **Window title:** Electron blocks `page-title-updated`, so Inertia `<Head title>` won't change it. Use `Window::get('main')->title(...)`.

## 3. Notifications

```php
use Native\Desktop\Facades\Notification;

Notification::new()                       // fresh instance (see Gotchas: the facade instance is cached)
    ->reference("review:{$review->id}")   // optional custom id, echoed back in click events (else auto-generated)
    ->title('Review finished')            // default config('app.name')
    ->message("PR #{$review->number}")    // REQUIRED: body is an uninitialised typed property
    ->show();                             // also: ->silent(), ->sound('Ping'), ->hasReply('…'), ->addAction('Open')
```

**Click events** (`Native\Desktop\Events\Notifications\*`; the trailing `$event` arg is Electron's event as JSON):
- `NotificationClicked(string $reference, string $event)`
- `NotificationActionClicked(string $reference, int $index, string $event)`
- `NotificationReply(string $reference, string $reply, string $event)`
- `NotificationClosed(string $reference, string $event)`
- `->event(MyEvent::class)` replaces `NotificationClicked` with your class, built with named args `reference:` and `event:`. The class must implement `DispatchableFromNative`, or the click is refused.

```php
// app/Listeners/OpenReviewFromNotification.php (event discovery). Keep it SYNC: it runs inside the
// PHP-server request, so route() yields http://127.0.0.1:{port}. A queued listener would use APP_URL.
public function handle(NotificationClicked $event): void
{
    if (! str_starts_with($event->reference, 'review:')) {
        return;
    }
    $reviewId = (int) str($event->reference)->after('review:')->toString();
    Window::open('main'); // re-creates if closed, else show+focus (URL ignored)
    Window::get('main')->route('reviews.show', ['review' => $reviewId]); // params MUST be an array (TypeError otherwise)
}
```

## 4. Shell

```php
use Native\Desktop\Facades\Shell;

Shell::openExternal('https://github.com/org/repo/pull/12'); // system browser
Shell::showInFolder($absolutePath);                         // reveal in Finder/Explorer
Shell::openFile($absolutePath);                             // default app; returns error string ('' = ok)
Shell::trashFile($absolutePath);
```

## 5. MenuBar (tray), Dock, badges

```php
use Native\Desktop\Facades\{Menu, MenuBar};

MenuBar::create()                         // PendingCreateMenuBar; calling again replaces the tray
    ->onlyShowContextMenu()               // tray icon + menu, no popover window
    ->withContextMenu(Menu::make(
        Menu::route('dashboard', 'Open dashboard'),
        Menu::link('https://github.com', 'GitHub')->openInBrowser(),
        Menu::separator(),
        Menu::quit(),
    ))
    ->icon(public_path('menuBarIconTemplate.png')) // absolute path; default build/IconTemplate.png
    ->label('3')->tooltip('3 reviews running')
    ->showDockIcon();                     // REQUIRED alongside a main window, or the macOS Dock icon is hidden
```

- **Runtime updates:** `MenuBar::label('2')` (tray title, macOS only), `MenuBar::tooltip()`, `MenuBar::icon($path)`, `MenuBar::contextMenu(Menu::make(...))`, `MenuBar::show()`/`hide()`.
- **Events:** `Native\Desktop\Events\MenuBar\MenuBarClicked`, `MenuBarCreated`, …; `Native\Desktop\Events\Menu\MenuItemClicked(array $item, array $combo)`.
- **Dock is macOS only.** On Windows `app.dock` is undefined and the call silently returns 500.
  - Set and clear: `Dock::badge('3')`, `Dock::badge('')`.
  - Don't call `Dock::badge()` with no arg: the getter has a TypeError bug.
  - Also: `Dock::bounce('critical')`, `cancelBounce()`, `menu(Menu)`, `icon()`, `hide()`, `show()`.
- **`App::badgeCount(int)`** uses Electron `setBadgeCount`, which works on macOS/Linux only.
- **`App::openAtLogin(true)`**, `App::quit()`, `App::version()`.

## 6. Scheduler

- Electron runs `php artisan schedule:run` every 60s, aligned to the minute, in dev and production. Source: `resources/electron/electron-plugin/src/index.ts` (`startScheduler`/`runScheduler`) and `src/server/php.ts` (`startScheduler`).
- It starts only after the PHP server is up and gets the same env as the workers, so native facades work. Schedules go in `routes/console.php` as usual.
- **Each tick SIGTERMs the previous `schedule:run`.** A foreground task running longer than 60s gets killed. Keep tasks tiny (dispatch a job) or use `->runInBackground()`.
- The scheduler stops on system suspend and restarts on resume. Nothing runs while the app is closed, and missed runs are not caught up.
- A killed `->withoutOverlapping()` keeps its lock for 24h by default, so pass an expiry: `->withoutOverlapping(10)`.

## 7. Queue workers (`queue_workers` in `config/prism.php`)

```php
'queue_workers' => [
    'default' => ['queues' => ['default'], 'memory_limit' => 128, 'timeout' => 600, 'sleep' => 3],
    'reviews' => ['queues' => ['reviews'], 'memory_limit' => 256, 'timeout' => 3600, 'sleep' => 3],
],
// ReviewPullRequest::dispatch($pr)->onQueue('reviews');
```

- **PRism starts its own workers:** `App\Services\DesktopWorkers::start()`, called from `NativeAppServiceProvider::boot()` when the app launches and from the scheduler every minute. **Keep `queue_workers` in `config/nativephp.php` empty.** NativePHP asks for the workers listed there on every web request (`NativeServiceProvider::fireUpQueueWorkers()`), including the window-closed event Electron sends while the app quits. That started a worker nothing ever stopped, so after every update an old version's worker went on taking jobs beside the new one.
- **Leftovers:** `DesktopWorkers::stopLeftovers()` sends `queue:restart` at launch, before the new workers start, so a worker from an earlier launch stops once it finishes its job. On macOS, look for one with `ps -axo pid,ppid,lstart,command | grep queue:work`: its parent process id is 1.
- **Parsing:** `Native\Desktop\DataObjects\QueueConfig::fromConfigArray()`. Defaults are `queues ['default']`, `memory_limit 128`, `timeout 60`, `sleep 3`.
- **Starting one:** `Native\Desktop\QueueWorker::up()` calls `ChildProcess::artisan([...], 'queue_{key}', persistent: true, iniSettings: ['memory_limit' => "{n}M"])`. It is idempotent per alias, and Electron restarts a worker 1s after it exits.
- **Command:** `queue:listen` when `app()->isLocal()` (dev), else `queue:work`, with `--name={key} --queue=… --memory --timeout --sleep --quiet`. There is no `--connection`, so it uses the forced `database` connection on sqlite `nativephp`. There is no `--tries`, so tries is 1.
- **Timeout:**
  - Dev: the `queue:listen` Symfony Process timeout applies per job.
  - **Production: not enforced.** The bundled PHP has no `pcntl` (check with `php -m` on the binary in `nativephp/binaries`), so `queue:work` never arms SIGALRM. A job's `$timeout` is ignored too.
  - Enforce limits with `Process::timeout(1800)`, which works without pcntl.
- **`retry_after`:** `config/queue.php` → `connections.database.retry_after` (`DB_QUEUE_RETRY_AFTER`, default 90). Keep it above your longest job (e.g. 1900), run only one worker per long queue, or renew the job's `reserved_at` while it works, as `RunPullRequestReview::holdJob()` does for ultracode reviews that take up to an hour.
- **Quitting the app** tree-kills the workers and their children. The in-flight job stays reserved. On next launch it is re-reserved with attempts=2 > tries=1 and marked failed. Give such jobs a `failed()` handler or `$tries = 2`.
- **Manual control:** `Native\Desktop\Facades\QueueWorker::up('reviews')` / `::down('reviews')`. The `native:run --no-queue` flag does nothing (`NATIVE_PHP_SKIP_QUEUE` is never read).

## 8. Child processes, PATH, environment

- **macOS/Linux PATH:** `resources/electron/src/main/index.js` calls `fixPath()` (fix-path v5) at startup. It replaces `process.env.PATH` with your login shell's PATH (`$SHELL -ilc env`), so Homebrew, `~/.local/bin`, nvm etc. resolve even when the app is launched from Finder.
- **Only PATH is imported.** Exports from shell profiles (`GH_TOKEN`, `ANTHROPIC_API_KEY`, …) are absent. `gh`/`claude` must rely on their own stored auth (keychain, `~/.config/gh`, `~/.claude`). `HOME` is present.
- **Windows:** `fixPath` is a no-op. The app inherits Explorer's env, i.e. user+system PATH as of login, so newly installed CLIs may need a re-login. npm CLIs are `.cmd` shims.
- **What children inherit:**
  - The PHP server and the scheduler get `{...process.env, ...nativeEnv}`.
  - Queue workers and `ChildProcess` (Electron `utilityProcess`) get `{...process.env, ...yourEnv, ...nativeEnv}`.
  - So `Illuminate\Support\Facades\Process` in a job inherits that PATH.
- **Recommendations:** resolve absolute binary paths once (`which`, or `where` when `Native\Desktop\Support\Environment::isWindows()`), allow a user override (Settings/DB), and always set `->path($repo)`, `->timeout()` and explicit `->env([...])`.
- **Name clash:** `Native\Desktop\Facades\Process` (Electron arch/platform/uptime) clashes with `Illuminate\Support\Facades\Process`. Alias your imports.
- **Single-threaded server:** the built-in `php -S` handles one request at a time. A slow controller freezes the UI and delays Electron→PHP events. **Never run claude/gh inside a request; dispatch a job.**
- **Daemons:** for an Electron-managed long-running process use `ChildProcess::start($cmd, $alias, cwd: …, env: …, persistent: false)`. Its output arrives as `Events\ChildProcess\MessageReceived`/`ErrorReceived`.

## 9. Settings and php.ini

```php
use Native\Desktop\Facades\Settings;

Settings::set('claude.binary', '/opt/homebrew/bin/claude'); // electron-store: {userData}/config.json
Settings::get('claude.binary', fn () => 'claude');          // null => default (closure allowed)
Settings::forget('claude.binary'); Settings::clear();       // event: Events\Settings\SettingChanged($key, $value)
```

- Settings live outside the DB, so they survive `native:migrate:fresh`.
- Every Settings call is HTTP to Electron, so it throws outside the app (tests, `php artisan serve`).
- `NativeAppServiceProvider implements Native\Desktop\Contracts\ProvidesPhpIni`, whose `phpIni(): array` returns ini directives.
  - Electron reads them once at launch (`artisan native:php-ini`) and passes them as `-d` flags to the server, the scheduler and every PHP child (queue workers).
  - Defaults: `memory_limit=512M`, `curl.cainfo`/`openssl.cafile` = bundled cacert. A worker's `memory_limit` overrides yours.
  - Restart the app after changing them.

## 10. Building

```bash
php artisan native:build mac arm64      # or: mac x64 | mac all | win x64 ; --publish uses the updater provider
```

- **Output:** `nativephp/electron/dist/`.
- **PHP binaries:** the build downloads the PHP for each target (`nativephp/binaries/{branch}/{os}/{arch}/php-{minor}.zip`), so it needs network access and the version is no longer pinned in `composer.lock`. Set `NATIVEPHP_BIN_SOURCE=local` and `composer require nativephp/php-bin` to take it from Composer instead.
- **Set in `.env`:**
  - `NATIVEPHP_APP_ID` (the default `com.nativephp.app` must change).
  - `NATIVEPHP_APP_VERSION` (drives migrations).
  - `APP_NAME` (product name and userData dir).
  - Optional: `NATIVEPHP_APP_AUTHOR`, `NATIVEPHP_DEEPLINK_SCHEME`, `NATIVEPHP_UPDATER_ENABLED` (default false, see "Apps that install their own updates" below).
- **`.env` in the build:** it is copied into the build, then every key matching `cleanup_env_keys` (Str::is patterns) is removed. That includes `APP_KEY` (see "Signed events" above), `GITHUB_*`, `AWS_*`, `AZURE_*`, `DO_SPACES_*`, `*_SECRET`, `BIFROST_*` and `NATIVEPHP_APPLE_*`, plus all comments.
- **Forced log settings in builds:** `LOG_STACK=daily`, `LOG_DAILY_DAYS=3`, `LOG_LEVEL=warning`, so `Log::info` is dropped.
- **Hooks:** add `'npm run build'` to `nativephp.prebuild` (runs in base_path, 300s timeout) so `public/build` exists. Use `postbuild` for cleanup. A prebuild command that fails does not stop the build: NativePHP prints the error and carries on.
- **Signing:** `NATIVEPHP_APPLE_ID`, `NATIVEPHP_APPLE_ID_PASS`, `NATIVEPHP_APPLE_TEAM_ID` (notarization). Azure Trusted Signing env vars for Windows.
- **Apps that install their own updates** (`nativephp.updater`, electron-updater):
  - With `NATIVEPHP_UPDATER_ENABLED=true` the build embeds `app-update.yml` in the app and writes `latest.yml` / `latest-mac.yml` beside the installers. At launch the shell runs `checkForUpdatesAndNotify()`: it reads that file from the latest GitHub release, downloads the installer in the background and installs it on quit. It looks only at launch, so `App\Jobs\CheckForUpdates` asks it again (`AutoUpdater::checkForUpdates()`) when it finds a release. Nothing happens under `native:run`.
  - The provider is `github`, with the owner and repository taken from `prism.repository` (`AppServiceProvider`). `GITHUB_*` is stripped from the built `.env`, which is fine: the running app reads `app-update.yml`, and from config only `nativephp.updater.enabled`.
  - **Knowing a download is done, and installing it without waiting for a quit** ("Restart and install" in Settings → About). Don't rely on the shell's `UpdateDownloaded` event: the shell starts looking for updates before PHP is listening, and `notifyLaravel` drops what it can't deliver. `App\Services\DownloadedUpdate` reads the updater's own files: `updaterCacheDirName` in `app-update.yml` (two folders above `base_path()` in an installed copy, on both systems) names a folder in `~/Library/Caches` (macOS) or `%LOCALAPPDATA%` (Windows), and `pending/update-info.json` in it names the downloaded file once it is complete and has passed its checksum. The last download stays there after it is installed, so compare its version with the running one (`UpdateChecker::readyVersion()`). `AutoUpdater::quitAndInstall()` then closes the app, installs and opens it again; on Windows the installer shows its progress window. It installs what the running shell has downloaded or checked again since it started, which it does at every launch. Don't call `AutoUpdater::checkForUpdates()` just to find out: on a Mac a second check can collide with Squirrel fetching the first download.
  - **Asking for a download** goes through `UpdateChecker::download()`, which calls `AutoUpdater::checkForUpdates()` only when the shell has something left to do: not once the latest release is in `pending/` (the collision above), and not while it is downloading. A download in progress is a `pending/temp-…` file that is still being written (`DownloadedUpdate::isDownloading()`); the updater renames it when it is complete.
  - **Letting the user start downloads** (the switch in Settings → About). The shell reads `updater.enabled` once, at launch, from `php artisan native:config`, and with it on it looks for a release and downloads it before the app is up. `App\Listeners\LetUserStartUpdateDownloads` answers that command with the updater off when the switch is off, unless a downloaded version is still waiting: `quitAndInstall()` only installs a download the shell has seen since it started. `CommandStarting` is not dispatched in tests (`Kernel` skips it under `runningUnitTests()`), so the test fires the event itself; to try the real thing, run `native:config` with `APP_DEBUG=false NATIVEPHP_RUNNING=true NATIVEPHP_DATABASE_PATH=<a sqlite file>`. A shell that was told the updater is off still downloads when asked: `autoDownload` and `autoInstallOnAppQuit` are electron-updater's own defaults.
  - **macOS needs a certificate.** Squirrel.Mac checks the update against the running app's designated requirement. For an ad hoc signed app that is its own `cdhash`, which no other build has, so the update is downloaded and then refused ("code failed to satisfy specified code requirement(s)"). Reproduce the check with `codesign --verify --deep --strict -R='<requirement of the running app, from codesign -d -r->' New.app`. Windows has no such check for an unsigned app.
  - **Windows must stay unsigned, or be signed with a certificate Windows trusts.** electron-builder signs the Windows app with whatever `CSC_LINK` holds and then writes `publisherName` into its `app-update.yml`. A copy with that line runs `Get-AuthenticodeSignature` on each downloaded installer and refuses it unless the status is `Valid` and the publisher matches ("New version … is not signed by the application owner"). A self-signed certificate is never `Valid` on a user's PC: 0.30.0 and 0.31.0 were signed with the macOS one and can't update themselves. The Release workflow exports the certificate for the macOS build only, and its update files check fails a Windows build whose installer installed copies would refuse.
  - **A self-signed certificate is enough.** Its requirement is `identifier "…" and certificate leaf = H"…"`, the same for every build signed with it, so each release must be signed with that one certificate: a new one (or a Developer ID after it) is refused by the copies already installed. Tried on GitHub's Macs in December 2026, on a Mac that had never seen the certificate.
  - electron-builder only signs with a certificate `security find-identity -v -p codesigning` calls valid, and a self-signed one is valid only where it is trusted. The Release workflow's "Trust a self-signed signing certificate" step does that on the build machine (`sudo security add-trusted-cert -d -r trustRoot -p codeSign`). It is written out in the workflow, which comes from `main`, so that rebuilding an older version gets it too. A self-signed build has no team, like an ad hoc one, so it needs the same library validation entitlement.
  - So the Release workflow sets `NATIVEPHP_UPDATER_ENABLED=true` for Windows, and for macOS only when the `CSC_LINK` secret exists, and fails the build when `latest*.yml` or `app-update.yml` is missing. Every release after the first self-updating one must carry those files.
- **macOS builds without a certificate:**
  - electron-builder leaves the app unsigned unless its config asks for the identity `-` (ad hoc). Nothing in the build fails, and on Apple Silicon macOS reports a downloaded copy of an unsigned app as "damaged". That is how 0.28.0 shipped.
  - The prebuild command `php artisan prism:prepare-desktop-build` adds that identity to the Electron project's `electron-builder.mjs`, and the entitlement an app signed ad hoc or with a self-signed certificate needs to `build/entitlements.mac.plist`.
  - After upgrading `nativephp/desktop`, which brings a new electron-builder, build on a Mac and run `bash .github/scripts/check-macos-signature.sh nativephp/electron/dist/mac/*.app nativephp/electron/dist/mac-arm64/*.app` before merging. The Release workflow runs the same check before it attaches the installers.
  - A trial build in CI must be started by a push, not a pull request: electron-builder skips signing when `GITHUB_BASE_REF` is set.

## 11. Testing (Pest)

`NATIVEPHP_RUNNING` is unset in tests, so phpunit.xml's DB applies. Native facades still POST to `http://localhost:4000/api/…` and throw unless faked.
- **Fakes with `::fake()`:** `Window` (WindowManagerFake), `ChildProcess`, `QueueWorker`, `Shell`, `GlobalShortcut`, `PowerMonitor`.
- **No fake** for `Notification`, `MenuBar`, `Dock`, `Settings`, `App`. Use `Http::fake()` (verified: `Client` uses the Http facade).
- Native `Notification::fake()` does not exist. `Illuminate\Support\Facades\Notification::fake()` fakes Laravel notifications, which is a different thing.

```php
use Illuminate\Support\Facades\Http;
use Native\Desktop\Events\Notifications\NotificationClicked;
use Native\Desktop\Facades\{Shell, Window};
use Native\Desktop\Windows\Window as NativeWindow;

it('notifies when a review finishes', function () {
    Http::fake(['*/notification' => Http::response(['reference' => 'review:1'])]);
    // ... run the job ...
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/notification')
        && $request['title'] === 'Review finished');
});

it('opens the review window on notification click', function () {
    Http::fake();                                     // route()/title() on returned windows still POST
    $windows = Window::fake()->alwaysReturnWindows([new NativeWindow('main')]); // required, else open() fails
    event(new NotificationClicked('review:1', '{}'));
    $windows->assertOpened('main');                   // also assertClosed/Shown/Hidden/Reloaded, assertOpenedCount
});

it('opens the PR externally', function () {
    $shell = Shell::fake();
    // ... act ...
    $shell->assertOpenedExternal('https://github.com/org/repo/pull/1'); // assertShowInFolder, assertOpenedFile
});
```

The other fakes have their own assertions:
- `ChildProcessFake`: `assertStarted`, `assertPhp`, `assertArtisan`, `assertStop`, `assertMessage`.
- `QueueWorkerFake`: `assertUp(fn (QueueConfig $c) => …)`, `assertDown('reviews')`.

## 12. Gotchas

- **The facade instance is cached per request/job.** Repeated `Notification::title()->…->show()` calls reuse one object: actions pile up and the previous `reference` is resent. Use `Notification::new()`.
- **Native calls fail outside the app** (serve, tests, tinker) with `ConnectionException`. Guard optional UI side effects with `config('nativephp-internal.running')`.
- **`url()`/`route()` in jobs and the scheduler use `APP_URL`**, not the random `127.0.0.1` port. Build window URLs only in HTTP context: `NativeAppServiceProvider::boot()`, controllers, and sync listeners for Electron events.
- **`NativeAppServiceProvider::boot()` runs again** when the macOS Dock icon is clicked with no windows open. Keep it idempotent.
- **Windows quits the app when the last window closes** (`window-all-closed`), which stops workers and the scheduler. macOS keeps running.
- **The bundled PHP lacks `pcntl`, `posix`, `pdo_mysql` and `pdo_pgsql`.** Sqlite only, no job timeouts, no graceful worker shutdown.
- **Vue/Inertia can listen to events in the browser:** `window.Native.on('Native\\Desktop\\Events\\…', (payload) => …)`. Your own events whose `broadcastOn()` includes `new Channel('nativephp')` are forwarded to every window.
