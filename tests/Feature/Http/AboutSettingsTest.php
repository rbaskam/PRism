<?php

use App\Services\AppSettings;
use App\Services\UpdateChecker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Native\Desktop\Facades\QueueWorker;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['prism.version' => 'v0.1.0', 'prism.repository' => 'acme/prism']);
    $this->changelogPath = tempnam(sys_get_temp_dir(), 'changelog');
    config(['prism.changelog_path' => $this->changelogPath]);
    onboardedAccount();
});

afterEach(function () {
    @unlink($this->changelogPath);

    if (isset($this->updatesFolder)) {
        File::deleteDirectory($this->updatesFolder);
    }
});

/**
 * An installed copy of the desktop app that installs its own updates, as the release builds are.
 */
function installedCopy(): void
{
    config([
        'nativephp.updater.enabled' => true,
        'nativephp-internal.running' => true,
        'nativephp-internal.secret' => 'test-native-secret',
    ]);
    app()->detectEnvironment(fn (): string => 'production');
    QueueWorker::fake();
}

/**
 * Click a button on the About page of an installed copy. Outside the test environment the app checks the page's
 * request token, so the request carries one.
 *
 * @param  array<string, mixed>  $data
 */
function submitFromAboutPage(string $method, string $routeName, array $data = []): TestResponse
{
    return test()
        ->withHeader('X-NativePHP-Secret', 'test-native-secret')
        ->withSession(['_token' => 'page-token'])
        ->from(route('settings.about'))
        ->{$method}(route($routeName), [...$data, '_token' => 'page-token']);
}

/**
 * Click "Restart and install" in an installed copy.
 */
function restartAndInstall(): TestResponse
{
    return submitFromAboutPage('post', 'updates.install');
}

/**
 * The app has found version 0.2.0 on GitHub, newer than the 0.1.0 that is running.
 */
function newerReleaseFound(): void
{
    app(AppSettings::class)->set(UpdateChecker::LATEST_RELEASE, [
        'version' => '0.2.0',
        'name' => 'v0.2.0',
        'url' => 'https://example.com/releases/v0.2.0',
        'download_url' => 'https://example.com/PRism-0.2.0.dmg',
        'notes' => '',
        'published_at' => '2026-10-20T10:00:00Z',
    ]);
}

it('shows the running version, the last update check and the changelog', function () {
    file_put_contents($this->changelogPath, "# Changelog\n\n## [Unreleased]\n\n### Fixed\n\n- Coming soon\n\n## [0.2.0] - 2026-10-20\n\n### Added\n\n- Dark mode\n\n## [0.1.0] - 2026-10-01\n\n### Added\n\n- First release\n");
    $settings = app(AppSettings::class);
    $settings->set(UpdateChecker::LATEST_RELEASE, [
        'version' => '0.2.0',
        'name' => 'v0.2.0',
        'url' => 'https://example.com/releases/v0.2.0',
        'download_url' => 'https://example.com/PRism-0.2.0.dmg',
        'notes' => '',
        'published_at' => '2026-10-20T10:00:00Z',
    ]);
    $settings->set(UpdateChecker::CHECKED_AT, '2026-11-01T09:00:00+00:00');

    $response = $this->get(route('settings.about'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/About')
        ->where('currentVersion', '0.1.0')
        ->where('latestRelease.version', '0.2.0')
        ->where('updateAvailable', true)
        ->where('updateReady', null)
        ->where('checkedAt', '2026-11-01T09:00:00+00:00')
        ->where('repositoryUrl', 'https://github.com/acme/prism')
        ->has('releases', 2)
        ->where('releases.0.version', '0.2.0')
        ->where('releases.0.notes', "### Added\n\n- Dark mode")
        ->where('unreleased', "### Fixed\n\n- Coming soon"));
});

it('says whether this copy installs new versions by itself', function (bool $builtWithUpdater) {
    installedCopy();
    config(['nativephp.updater.enabled' => $builtWithUpdater]);

    $response = $this->withHeader('X-NativePHP-Secret', 'test-native-secret')->get(route('settings.about'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/About')
        ->where('installsUpdates', $builtWithUpdater));
})->with([
    'a copy built with the updater' => [true],
    'a copy built without it' => [false],
]);

it('says whether new versions download by themselves, and whether one is downloading now', function (bool $automatic, bool $downloading) {
    installedCopy();
    newerReleaseFound();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, $automatic);

    if ($downloading) {
        File::put($this->updatesFolder.'/cache/prism-updater/pending/temp-PRism-0.2.0-arm64.zip', 'half the release');
    }

    $response = $this->withHeader('X-NativePHP-Secret', 'test-native-secret')->get(route('settings.about'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('downloadsAutomatically', $automatic)
        ->where('downloading', $downloading));
})->with([
    'left to the app, and downloading' => [true, true],
    'started by the user, and not downloading' => [false, false],
]);

it('downloads the new version when the user asks for it', function () {
    installedCopy();
    newerReleaseFound();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, false);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);

    $response = submitFromAboutPage('post', 'updates.download');

    $response->assertRedirect(route('settings.about'))->assertSessionHas('success', 'Downloading version 0.2.0…');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/api/auto-updater/check-for-updates'));
});

it('says the new version is ready rather than downloading it again', function () {
    installedCopy();
    newerReleaseFound();
    $this->updatesFolder = downloadedUpdate('PRism-0.2.0-arm64.zip');
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);

    $response = submitFromAboutPage('post', 'updates.download');

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('success', 'Version 0.2.0 has downloaded and is ready to install.');
    Http::assertNothingSent();
});

it('says to use the installer when the download cannot start', function () {
    installedCopy();
    newerReleaseFound();
    Exceptions::fake();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::failedConnection()]);

    $response = submitFromAboutPage('post', 'updates.download');

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('error', 'Could not start the download. Download the installer instead, and install it over this copy.');
});

it('starts downloading a version that checking for updates finds, unless the user starts downloads themselves', function (bool $automatic, string $message) {
    installedCopy();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, $automatic);
    Http::fake([
        'api.github.com/repos/acme/prism/releases/latest' => Http::response(['tag_name' => 'v0.2.0', 'name' => 'v0.2.0', 'html_url' => 'https://example.com/releases/v0.2.0', 'assets' => []]),
        '*/api/auto-updater/check-for-updates' => Http::response(),
    ]);

    $response = submitFromAboutPage('post', 'updates.check');

    $response->assertRedirect(route('settings.about'))->assertSessionHas('success', $message);
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/auto-updater/check-for-updates')))
        ->toHaveCount($automatic ? 1 : 0);
})->with([
    'downloads left to the app' => [true, 'Version 0.2.0 is available. Downloading it now…'],
    'downloads the user starts' => [false, 'Version 0.2.0 is available.'],
]);

it('says a version that has already downloaded is ready when checking for updates finds it', function () {
    installedCopy();
    $this->updatesFolder = downloadedUpdate('PRism-0.2.0-arm64.zip');
    Http::fake([
        'api.github.com/repos/acme/prism/releases/latest' => Http::response(['tag_name' => 'v0.2.0', 'name' => 'v0.2.0', 'html_url' => 'https://example.com/releases/v0.2.0', 'assets' => []]),
    ]);

    $response = submitFromAboutPage('post', 'updates.check');

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('success', 'Version 0.2.0 has downloaded and is ready to install.');
});

it('stops downloading new versions by itself when the user turns that off', function () {
    installedCopy();
    newerReleaseFound();
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);

    $response = submitFromAboutPage('put', 'updates.automatic', ['automatic' => false]);

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('success', 'New versions are no longer downloaded by themselves.');
    expect(app(AppSettings::class)->downloadsUpdatesAutomatically())->toBeFalse();
    Http::assertNothingSent();
});

it('downloads a version that is waiting as soon as the user turns automatic downloads on', function () {
    installedCopy();
    newerReleaseFound();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, false);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);

    $response = submitFromAboutPage('put', 'updates.automatic', ['automatic' => true]);

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('success', 'New versions are downloaded as soon as they are found.');
    expect(app(AppSettings::class)->downloadsUpdatesAutomatically())->toBeTrue();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/auto-updater/check-for-updates'));
});

it('needs to be told whether new versions download by themselves', function () {
    $response = $this->from(route('settings.about'))->put(route('updates.automatic'), ['automatic' => 'sometimes']);

    $response->assertRedirect(route('settings.about'))->assertSessionHasErrors('automatic');
    expect(app(AppSettings::class)->downloadsUpdatesAutomatically())->toBeTrue();
});

it('says on every page when a new version is downloaded and ready to install', function () {
    installedCopy();
    $this->updatesFolder = downloadedUpdate('PRism-0.2.0-arm64.zip');

    $response = $this->withHeader('X-NativePHP-Secret', 'test-native-secret')->get(route('settings.about'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('updateReady', '0.2.0'));
});

it('restarts the app to install the version it has downloaded', function () {
    installedCopy();
    $this->updatesFolder = downloadedUpdate('PRism-0.2.0-arm64.zip');
    Http::fake(['*/api/auto-updater/quit-and-install' => Http::response()]);

    $response = restartAndInstall();

    $response->assertRedirect(route('settings.about'))->assertSessionHas('success', 'Restarting to install version 0.2.0…');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/api/auto-updater/quit-and-install'));
});

it('does not restart the app while no new version is downloaded', function () {
    installedCopy();
    $this->updatesFolder = downloadedUpdate(fileName: null);

    $response = restartAndInstall();

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('error', "The new version hasn't finished downloading yet. Try again in a moment.");
    Http::assertNothingSent();
});

it('says how to install the new version when the desktop shell cannot be asked to restart', function () {
    installedCopy();
    config(['app.name' => 'PRism']);
    $this->updatesFolder = downloadedUpdate('PRism-0.2.0-arm64.zip');
    Http::fake(['*/api/auto-updater/quit-and-install' => Http::failedConnection()]);

    $response = restartAndInstall();

    $response->assertRedirect(route('settings.about'))
        ->assertSessionHas('error', 'Could not restart PRism. Quit it yourself, and version 0.2.0 is installed then.');
});

it('tells the user what checking for updates found', function (array $githubResponse, int $status, string $message) {
    Http::fake(['api.github.com/repos/acme/prism/releases/latest' => Http::response($githubResponse, $status)]);

    $response = $this->from(route('settings.about'))->post(route('updates.check'));

    $response->assertRedirect(route('settings.about'))->assertSessionHas('success', $message);
})->with([
    'a newer release' => [['tag_name' => 'v0.2.0', 'name' => 'v0.2.0', 'html_url' => 'https://example.com/releases/v0.2.0', 'assets' => []], 200, 'Version 0.2.0 is available.'],
    'the running release' => [['tag_name' => 'v0.1.0', 'name' => 'v0.1.0', 'html_url' => 'https://example.com/releases/v0.1.0', 'assets' => []], 200, "You're on the latest version (0.1.0)."],
    'no releases yet' => [['message' => 'Not Found'], 404, 'No releases have been published yet.'],
]);

it('explains that GitHub refused the update check', function () {
    Http::fake(['api.github.com/repos/acme/prism/releases/latest' => Http::response(['message' => 'API rate limit exceeded'], 403)]);

    $response = $this->from(route('settings.about'))->post(route('updates.check'));

    $response->assertRedirect(route('settings.about'))->assertSessionHas('error', 'Could not check for updates: GitHub returned 403.');
    expect(app(AppSettings::class)->get(UpdateChecker::LATEST_RELEASE))->toBeNull();
});

it('stops showing what is new once the user dismisses it', function () {
    app(AppSettings::class)->set(UpdateChecker::LAST_SEEN_VERSION, '0.0.9');

    $this->from(route('settings.about'))->post(route('whats-new.dismiss'))->assertRedirect(route('settings.about'));

    expect(app(UpdateChecker::class)->unseenVersion())->toBeNull()
        ->and(app(AppSettings::class)->get(UpdateChecker::LAST_SEEN_VERSION))->toBe('0.1.0');
});

it('does not say the app is up to date when GitHub cannot be reached', function () {
    Http::fake(['api.github.com/*' => Http::failedConnection()]);

    $this->from(route('settings.about'))->post(route('updates.check'))
        ->assertSessionMissing('success')
        ->assertSessionHas('error', 'Could not check for updates. Check your internet connection and try again.');
});
