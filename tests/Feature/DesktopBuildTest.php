<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Native\Desktop\Builder\Builder;
use Native\Desktop\Drivers\Electron\Facades\Updater;

it('leaves the app key out of the built app, so the desktop shell has no key to sign its events with', function () {
    $env = tempnam(sys_get_temp_dir(), 'env');
    File::put($env, implode("\n", ['APP_NAME=PRism', 'APP_KEY=base64:'.base64_encode(random_bytes(32)), 'APP_ENV=production', '']));

    Builder::make()->cleanEnvFile($env);

    expect(File::get($env))
        ->toContain('APP_NAME=PRism', 'APP_ENV=production')
        ->not->toContain('APP_KEY');

    File::delete($env);
});

it('encrypts with its own installation key in an installed copy, which comes without an app key', function () {
    $storage = sys_get_temp_dir().'/prism-storage-'.uniqid();
    app()->useStoragePath($storage);
    app()->detectEnvironment(fn (): string => 'production');
    config(['nativephp-internal.running' => true, 'app.key' => null]);

    (new AppServiceProvider(app()))->register();

    expect(config('app.key'))->toBe(trim(File::get("{$storage}/app/private/installation.key")))
        ->and(Crypt::decryptString(Crypt::encryptString('ghp_test')))->toBe('ghp_test');

    File::deleteDirectory($storage);
});

it('builds an app that looks for its updates in the GitHub releases of the repository it is released from', function () {
    config([
        'prism.repository' => 'acme/prism',
        'nativephp.updater.providers.github.owner' => null,
        'nativephp.updater.providers.github.repo' => null,
    ]);

    (new AppServiceProvider(app()))->register();

    expect(Updater::builderOptions())->toMatchArray(['provider' => 'github', 'owner' => 'acme', 'repo' => 'prism', 'private' => false]);
});

it('keeps the repository a build names for its updates', function () {
    config([
        'prism.repository' => 'acme/prism',
        'nativephp.updater.providers.github.owner' => 'octocat',
        'nativephp.updater.providers.github.repo' => 'prism-builds',
    ]);

    (new AppServiceProvider(app()))->register();

    expect(Updater::builderOptions())->toMatchArray(['owner' => 'octocat', 'repo' => 'prism-builds']);
});
