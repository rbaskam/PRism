<?php

use App\Services\AppSettings;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

it('lets the desktop shell look for updates at launch only while downloads are left to the app', function (bool $downloadsAutomatically) {
    config(['nativephp.updater.enabled' => true]);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, $downloadsAutomatically);

    event(new CommandStarting('native:config', new ArrayInput([]), new NullOutput));

    expect(config('nativephp.updater.enabled'))->toBe($downloadsAutomatically);
})->with([
    'downloads left to the app' => [true],
    'downloads the user starts' => [false],
]);

it('lets the desktop shell look at launch for a version the user downloaded that is still waiting to be installed', function () {
    config(['prism.version' => '0.1.0', 'nativephp.updater.enabled' => true, 'nativephp-internal.running' => true]);
    app()->detectEnvironment(fn (): string => 'production');
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, false);
    $folder = downloadedUpdate('PRism-0.2.0-arm64.zip');

    try {
        event(new CommandStarting('native:config', new ArrayInput([]), new NullOutput));

        expect(config('nativephp.updater.enabled'))->toBeTrue();
    } finally {
        File::deleteDirectory($folder);
    }
});

it('only changes what the desktop shell is told when it asks for its settings', function () {
    config(['nativephp.updater.enabled' => true]);
    app(AppSettings::class)->set(AppSettings::DOWNLOAD_UPDATES_AUTOMATICALLY, false);

    event(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput));

    expect(config('nativephp.updater.enabled'))->toBeTrue();
});

it('lets the desktop shell look for updates on a first launch, before the database exists', function () {
    config(['nativephp.updater.enabled' => true]);
    Schema::drop('settings');

    event(new CommandStarting('native:config', new ArrayInput([]), new NullOutput));

    expect(config('nativephp.updater.enabled'))->toBeTrue();
});
