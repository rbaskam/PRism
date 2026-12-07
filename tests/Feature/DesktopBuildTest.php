<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Native\Desktop\Builder\Builder;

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
