<?php

use App\Console\Commands\PrepareDesktopBuild;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;

/*
 * Every test prepares a stand-in for the Electron project, so the real one under vendor/ is never changed.
 */
beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/prism-electron-'.uniqid();
    File::ensureDirectoryExists($this->directory);

    $this->builderConfig = "{$this->directory}/electron-builder.mjs";
    File::put($this->builderConfig, <<<'JS'
        export default {
            appId: 'com.example.app',
            mac: {
                entitlementsInherit: 'build/entitlements.mac.plist',
            },
        };

        JS);

    $this->entitlements = "{$this->directory}/entitlements.mac.plist";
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
 * The signing identity a builder config gives electron-builder for a macOS build made with these environment
 * variables. Null means the config leaves it to electron-builder to find a certificate.
 *
 * @param  array<string, string>  $environment
 */
function macSigningIdentity(string $builderConfig, array $environment): ?string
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

        console.log(JSON.stringify(config.mac.identity ?? null));
        JS, $builderConfig])->throw();

    return json_decode($result->output());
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
it('signs a macOS build ad hoc unless the build has a certificate', function (array $environment, ?string $identity) {
    File::copy(ElectronServiceProvider::electronPath('electron-builder.mjs'), $this->builderConfig);
    expect(macSigningIdentity($this->builderConfig, $environment))->toBeNull();

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(macSigningIdentity($this->builderConfig, $environment))->toBe($identity);
})->with([
    'no certificate' => [[], '-'],
    'no certificate, and none to look for' => [['CSC_IDENTITY_AUTO_DISCOVERY' => 'false'], '-'],
    'a certificate file' => [['CSC_LINK' => 'certificate.p12'], null],
    'a named certificate' => [['CSC_NAME' => 'Acme Ltd (ABCDE12345)'], null],
    'a certificate from the keychain' => [['CSC_IDENTITY_AUTO_DISCOVERY' => 'true'], null],
]);

it('leaves the builder config alone when it already signs ad hoc', function () {
    $this->artisan('prism:prepare-desktop-build', $this->electronProject);
    $prepared = File::get($this->builderConfig);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(File::get($this->builderConfig))->toBe($prepared);
});

it('keeps the line endings of a builder config checked out on Windows', function () {
    File::put($this->builderConfig, str_replace("\n", "\r\n", File::get($this->builderConfig)));

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)->assertSuccessful();

    expect(File::get($this->builderConfig))->not->toMatch('/(?<!\r)\n/')
        ->and(macSigningIdentity($this->builderConfig, []))->toBe('-');
});

it('fails when a file has no place for its change, and still prepares the other file', function (string $file, string $contents, string $message, string $otherFile, string $otherChange) {
    File::put($this->{$file}, $contents);

    $this->artisan('prism:prepare-desktop-build', $this->electronProject)
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(File::get($this->{$file}))->toBe($contents)
        ->and(File::get($this->{$otherFile}))->toContain($otherChange);
})->with([
    'a builder config without mac settings' => [
        'builderConfig', "export default {\n    appId: 'com.example.app',\n};\n", 'Could not find the mac settings to update',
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
