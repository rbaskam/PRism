<?php

use App\Services\AppSettings;
use App\Services\UpdateChecker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

afterEach(function () {
    if (isset($this->updatesFolder)) {
        File::deleteDirectory($this->updatesFolder);
    }
});

/**
 * An installed copy running 0.1.0 that installs its own updates and has found 0.2.0 on GitHub.
 */
function selfUpdatingCopyThatFoundARelease(): void
{
    config(['prism.version' => '0.1.0', 'nativephp.updater.enabled' => true, 'nativephp-internal.running' => true]);
    app()->detectEnvironment(fn (): string => 'production');
    app(AppSettings::class)->set(UpdateChecker::LATEST_RELEASE, [
        'version' => '0.2.0',
        'name' => 'v0.2.0',
        'url' => 'https://example.com/releases/v0.2.0',
        'download_url' => 'https://example.com/PRism-0.2.0.dmg',
        'notes' => '',
        'published_at' => null,
    ]);
}

it('reports a newer release on GitHub with the installer for this computer', function () {
    Http::preventStrayRequests();
    config(['prism.version' => '0.1.0', 'prism.repository' => 'rbaskam/PRism']);
    Http::fake(['api.github.com/repos/rbaskam/PRism/releases/latest' => Http::response([
        'tag_name' => 'v0.2.0',
        'name' => 'v0.2.0',
        'html_url' => 'https://github.com/rbaskam/PRism/releases/tag/v0.2.0',
        'body' => '### Added\n\n- Things',
        'published_at' => '2026-10-13T10:00:00Z',
        'assets' => [
            ['name' => 'PRism-0.2.0-arm64.dmg', 'browser_download_url' => 'https://example.com/arm64.dmg'],
            ['name' => 'PRism-0.2.0-x64.dmg', 'browser_download_url' => 'https://example.com/x64.dmg'],
            ['name' => 'PRism-0.2.0-setup-x64.exe', 'browser_download_url' => 'https://example.com/setup.exe'],
            ['name' => 'PRism-0.2.0.AppImage', 'browser_download_url' => 'https://example.com/linux.AppImage'],
        ],
    ])]);
    $updates = app(UpdateChecker::class);

    $latest = $updates->check();

    expect($latest['version'])->toBe('0.2.0')
        ->and($updates->updateIsAvailable())->toBeTrue()
        ->and($latest['download_url'])->toStartWith('https://example.com/');
});

it('does not offer an update when running the latest release', function () {
    Http::preventStrayRequests();
    config(['prism.version' => '0.2.0', 'prism.repository' => 'rbaskam/PRism']);
    Http::fake(['api.github.com/repos/rbaskam/PRism/releases/latest' => Http::response([
        'tag_name' => 'v0.2.0', 'name' => '', 'html_url' => 'https://github.com/x', 'body' => '', 'assets' => [],
    ])]);

    app(UpdateChecker::class)->check();

    expect(app(UpdateChecker::class)->updateIsAvailable())->toBeFalse();
});

it('shows what is new only after an update, not on a fresh install', function () {
    config(['prism.version' => '0.1.0']);
    $updates = app(UpdateChecker::class);

    expect($updates->unseenVersion())->toBeNull();

    config(['prism.version' => '0.2.0']);

    expect($updates->unseenVersion())->toBe('0.2.0');

    $updates->markVersionSeen();

    expect($updates->unseenVersion())->toBeNull();
});

it('installs updates by itself only as an installed copy built with the updater', function (bool $builtWithUpdater, bool $runsInDesktopApp, string $environment, bool $installsUpdates) {
    config(['nativephp.updater.enabled' => $builtWithUpdater, 'nativephp-internal.running' => $runsInDesktopApp]);
    app()->detectEnvironment(fn (): string => $environment);

    expect(app(UpdateChecker::class)->installsUpdates())->toBe($installsUpdates);
})->with([
    'an installed copy built with the updater' => [true, true, 'production', true],
    'an installed copy built without it' => [false, true, 'production', false],
    'the desktop app run from source' => [true, true, 'local', false],
    'the web version' => [true, false, 'production', false],
]);

it('has a new version ready to install once the desktop shell has downloaded it', function (string $running, bool $installsUpdates, ?string $ready) {
    config(['prism.version' => $running, 'nativephp.updater.enabled' => $installsUpdates, 'nativephp-internal.running' => true]);
    app()->detectEnvironment(fn (): string => 'production');
    $folder = downloadedUpdate('PRism-0.2.0-arm64.zip');

    try {
        expect(app(UpdateChecker::class)->readyVersion())->toBe($ready);
    } finally {
        File::deleteDirectory($folder);
    }
})->with([
    'a newer version than the one running' => ['0.1.0', true, '0.2.0'],
    'the version that is already running, kept from the last update' => ['0.2.0', true, null],
    'an older version than the one running' => ['0.3.0', true, null],
    'a copy that does not install updates' => ['0.1.0', false, null],
]);

it('asks the desktop shell to download a new release', function () {
    Http::preventStrayRequests();
    selfUpdatingCopyThatFoundARelease();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);
    $updates = app(UpdateChecker::class);

    $downloading = $updates->download();

    expect($downloading)->toBeTrue()
        ->and($updates->isDownloading())->toBeTrue();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/api/auto-updater/check-for-updates'));
});

it('does not ask the desktop shell for a release it is downloading or has downloaded', function (?string $inTheUpdatersFolder, bool $downloading) {
    Http::preventStrayRequests();
    selfUpdatingCopyThatFoundARelease();
    $this->updatesFolder = downloadedUpdate(str_starts_with((string) $inTheUpdatersFolder, 'temp-') ? null : $inTheUpdatersFolder);
    File::put($this->updatesFolder.'/cache/prism-updater/pending/'.$inTheUpdatersFolder, 'the release');
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);
    $updates = app(UpdateChecker::class);

    expect($updates->download())->toBe($downloading)
        ->and($updates->isDownloading())->toBe($downloading);
    Http::assertNothingSent();
})->with([
    'a release that is downloading' => ['temp-PRism-0.2.0-arm64.zip', true],
    'a release that has downloaded' => ['PRism-0.2.0-arm64.zip', false],
]);

it('takes a download as started for half a minute after asking for it, and asks once', function () {
    Http::preventStrayRequests();
    $this->freezeTime();
    selfUpdatingCopyThatFoundARelease();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);
    $updates = app(UpdateChecker::class);

    $updates->download();
    $updates->download();

    Http::assertSentCount(1);
    expect($updates->isDownloading())->toBeTrue();

    $this->travel(31)->seconds();

    expect($updates->isDownloading())->toBeFalse();
});

it('says the download did not start when the desktop shell cannot be asked', function () {
    Http::preventStrayRequests();
    Exceptions::fake();
    selfUpdatingCopyThatFoundARelease();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::failedConnection()]);
    $updates = app(UpdateChecker::class);

    expect($updates->download())->toBeFalse()
        ->and($updates->isDownloading())->toBeFalse();
    Exceptions::assertReported(ConnectionException::class);
});

it('has nothing to download in a copy that does not install updates', function () {
    Http::preventStrayRequests();
    selfUpdatingCopyThatFoundARelease();
    config(['nativephp.updater.enabled' => false]);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);

    expect(app(UpdateChecker::class)->download())->toBeFalse();
    Http::assertNothingSent();
});

it('downloads a new release by itself unless the user starts downloads themselves', function (bool $automatic) {
    Http::preventStrayRequests();
    selfUpdatingCopyThatFoundARelease();
    $this->updatesFolder = downloadedUpdate(fileName: null);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, $automatic);
    Http::fake(['*/api/auto-updater/check-for-updates' => Http::response()]);
    $updates = app(UpdateChecker::class);

    expect($updates->downloadsAutomatically())->toBe($automatic)
        ->and($updates->downloadInBackground())->toBe($automatic);
    Http::assertSentCount($automatic ? 1 : 0);
})->with([
    'left on' => [true],
    'turned off' => [false],
]);
