<?php

use App\Jobs\CheckForUpdates;
use App\Services\AppSettings;
use App\Services\UpdateChecker;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'app.name' => 'PRism',
        'prism.version' => '0.1.0',
        'prism.repository' => 'acme/prism',
        'nativephp-internal.running' => true,
    ]);
    // An installed copy: one run from source never installs updates, whatever it was built with.
    app()->detectEnvironment(fn (): string => 'production');
});

/**
 * GitHub has a newer release, and the desktop shell shows notifications. How the shell answers when it is asked to
 * look for the update is up to the test.
 */
function fakeNewerRelease(PromiseInterface|Closure|null $shellAskedToUpdate = null): void
{
    Http::fake([
        'api.github.com/repos/acme/prism/releases/latest' => Http::response([
            'tag_name' => 'v0.2.0',
            'name' => 'v0.2.0',
            'html_url' => 'https://example.com/releases/v0.2.0',
            'assets' => [],
        ]),
        '*/api/notification' => Http::response(['reference' => 'x']),
        '*/api/auto-updater/check-for-updates' => $shellAskedToUpdate ?? Http::response(),
    ]);
}

it('tells the user where to download a new release when this copy does not install it', function () {
    config(['nativephp.updater.enabled' => false]);
    fakeNewerRelease();

    CheckForUpdates::dispatchSync();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'PRism 0.2.0 is available'
        && $request['body'] === 'Open Settings → About to download it.');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/auto-updater/'));
});

it('starts downloading a new release on a copy that installs updates by itself', function () {
    config(['nativephp.updater.enabled' => true]);
    fakeNewerRelease();

    CheckForUpdates::dispatchSync();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/api/auto-updater/check-for-updates'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'PRism 0.2.0 is available'
        && $request['body'] === 'It downloads in the background and is installed when you quit PRism.');
});

it('only announces a new release when the user starts downloads themselves', function () {
    config(['nativephp.updater.enabled' => true]);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, false);
    fakeNewerRelease();

    CheckForUpdates::dispatchSync();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'PRism 0.2.0 is available'
        && $request['body'] === 'Open Settings → About to download and install it.');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/auto-updater/'));
});

it('announces and downloads a release once, however often it finds it', function () {
    config(['nativephp.updater.enabled' => true]);
    fakeNewerRelease();

    CheckForUpdates::dispatchSync();
    CheckForUpdates::dispatchSync();

    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')))->toHaveCount(1)
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/auto-updater/check-for-updates')))->toHaveCount(1);
});

it('still announces a release when the desktop shell cannot be asked to download it', function () {
    config(['nativephp.updater.enabled' => true]);
    Exceptions::fake();
    fakeNewerRelease(shellAskedToUpdate: Http::failedConnection());

    CheckForUpdates::dispatchSync();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'PRism 0.2.0 is available');
    Exceptions::assertReported(ConnectionException::class);
});

it('leaves the check for later while offline', function () {
    Http::fake(['api.github.com/*' => Http::failedConnection()]);

    CheckForUpdates::dispatchSync();

    expect(app(UpdateChecker::class)->isDue())->toBeTrue();
});
