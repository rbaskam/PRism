<?php

use App\Console\Commands\PrepareDesktopBuild;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;

/*
 * Every test prepares a stand-in for the Electron project, so the real one under vendor/ is never changed. It is laid
 * out like an Electron project published into the app, which is where NativePHP looks first.
 */
beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/prism-electron-'.uniqid();
    File::ensureDirectoryExists("{$this->directory}/nativephp/electron/build");
    File::put("{$this->directory}/nativephp/electron/package.json", '{}');

    $this->builderConfig = "{$this->directory}/nativephp/electron/electron-builder.mjs";
    File::put($this->builderConfig, <<<'JS'
        export default {
            appId: 'com.example.app',
            mac: {
                entitlementsInherit: 'build/entitlements.mac.plist',
            },
        };

        JS);

    $this->entitlements = "{$this->directory}/nativephp/electron/build/entitlements.mac.plist";
    File::put($this->entitlements, <<<'PLIST'
        <?xml version="1.0" encoding="UTF-8"?>
        <plist version="1.0">
          <dict>
            <key>com.apple.security.cs.allow-jit</key>
            <true/>
          </dict>
        </plist>
        PLIST);

    $this->electronProject = ['--builder-config' => $this->builderConfig, '--entitlements' => $this->entitlements];
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

/**
 * What a builder config tells electron-builder about the signing identity of a macOS build made with these environment
 * variables. `['identity' => '-']` asks for an ad hoc signature. An empty array leaves it to electron-builder to find
 * a certificate, which is not the same as `['identity' => null]`: that tells it not to sign at all.
 *
 * @param  array<string, string>  $environment
 * @return array{identity?: string|null}
 */
function macIdentitySetting(string $builderConfig, array $environment): array
{
    $result = Process::env([
        // NativePHP's config reads the app's path as it loads.
        'APP_PATH' => dirname($builderConfig),
        'CSC_LINK' => false,
        'CSC_NAME' => false,
        'CSC_IDENTITY_AUTO_DISCOVERY' => false,
        ...$environment,
    ])->run(['node', '--input-type=module', '--eval', <<<'JS'
        import { pathToFileURL } from 'node:url';

        const { default: config } = await import(pathToFileURL(process.argv[1]));

        console.log(JSON.stringify('identity' in config.mac ? { identity: config.mac.identity } : {}));
        JS, $builderConfig])->throw();

    return json_decode($result->output(), true);
}

it('lets ad hoc signed macOS builds load their own frameworks', function () {
    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    $plist = simplexml_load_file($this->entitlements);
    $keys = array_map('strval', iterator_to_array($plist->dict->key, false));
    expect($keys)->toBe(['com.apple.security.cs.allow-jit', PrepareDesktopBuild::DISABLE_LIBRARY_VALIDATION])
        ->and($plist->dict->children()->count())->toBe(4);
});

it('leaves the entitlements alone when they are already prepared', function () {
    $this->artisan('prism:prepare-desktop-build', $this->electronProject);
    $prepared = File::get($this->entitlements);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(File::get($this->entitlements))->toBe($prepared);
});

/*
 * Checked on a copy of the config NativePHP ships, loaded the way electron-builder loads it, so an update of NativePHP
 * that moves or changes its mac settings fails here and not in a release.
 */
it('signs a macOS build ad hoc unless the build has a certificate', function (array $environment, array $identitySetting) {
    File::copy(ElectronServiceProvider::electronPath('electron-builder.mjs'), $this->builderConfig);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(macIdentitySetting($this->builderConfig, $environment))->toBe($identitySetting);
})->with([
    'no certificate' => [[], ['identity' => '-']],
    'no certificate, and none to look for' => [['CSC_IDENTITY_AUTO_DISCOVERY' => 'false'], ['identity' => '-']],
    'a certificate file' => [['CSC_LINK' => 'certificate.p12'], []],
    'a named certificate' => [['CSC_NAME' => 'Acme Ltd (ABCDE12345)'], []],
    'a certificate from the keychain' => [['CSC_IDENTITY_AUTO_DISCOVERY' => 'true'], []],
]);

it('leaves the builder config alone when it already signs ad hoc', function () {
    $this->artisan('prism:prepare-desktop-build', $this->electronProject);
    $prepared = File::get($this->builderConfig);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)
        ->expectsOutputToContain('already signs macOS builds without a certificate ad hoc')
        ->assertSuccessful();

    expect(File::get($this->builderConfig))->toBe($prepared);
});

it('replaces the rule an earlier run added to the builder config', function () {
    File::put($this->builderConfig, <<<'JS'
        export default {
            appId: 'com.example.app',
            mac: {
                // Added by `php artisan prism:prepare-desktop-build`: an earlier rule.
                identity: null,
                // End of what `php artisan prism:prepare-desktop-build` added.
                entitlementsInherit: 'build/entitlements.mac.plist',
            },
        };

        JS);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(File::get($this->builderConfig))->not->toContain('an earlier rule')
        ->and(macIdentitySetting($this->builderConfig, []))->toBe(['identity' => '-']);
});

it('keeps the line endings of a builder config checked out on Windows', function () {
    File::put($this->builderConfig, str_replace("\n", "\r\n", File::get($this->builderConfig)));

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(File::get($this->builderConfig))->not->toMatch('/(?<!\r)\n/')
        ->and(macIdentitySetting($this->builderConfig, []))->toBe(['identity' => '-']);
});

it('prepares the Electron project of the app when it is given no paths', function () {
    $this->app->setBasePath($this->directory);

    $this->artisan('prism:prepare-desktop-build')->assertSuccessful();

    expect(File::get($this->builderConfig))->toContain("identity: '-'")
        ->and(File::get($this->entitlements))->toContain(PrepareDesktopBuild::DISABLE_LIBRARY_VALIDATION);
});

it('fails when a file has no one place for its change, and still prepares the other file', function (string $file, string $contents, string $message, string $otherFile, string $otherChange) {
    File::put($this->{$file}, $contents);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(File::get($this->{$file}))->toBe($contents)
        ->and(File::get($this->{$otherFile}))->toContain($otherChange);
})->with([
    'a builder config without mac settings' => [
        'builderConfig', "export default {\n    appId: 'com.example.app',\n};\n", 'Found 0 `mac: {` lines',
        'entitlements', PrepareDesktopBuild::DISABLE_LIBRARY_VALIDATION,
    ],
    'a builder config with two sets of mac settings' => [
        'builderConfig', "export default {\n    mac: {\n    },\n    dmg: {\n        mac: {\n        },\n    },\n};\n", 'Found 2 `mac: {` lines',
        'entitlements', PrepareDesktopBuild::DISABLE_LIBRARY_VALIDATION,
    ],
    'entitlements without a dict' => [
        'entitlements', "<plist version=\"1.0\">\n</plist>\n", 'Could not find the <dict> to update',
        'builderConfig', "identity: '-'",
    ],
]);

it('fails when a file it prepares is missing', function (string $option, string $message) {
    $this->artisan('prism:prepare-desktop-build', [...$this->electronProject, $option => "{$this->directory}/missing"])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'the builder config' => ['--builder-config', 'Builder config not found'],
    'the entitlements' => ['--entitlements', 'Entitlements file not found'],
]);
