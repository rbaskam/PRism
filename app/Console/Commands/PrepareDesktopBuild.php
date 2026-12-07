<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;

/**
 * Runs before every `native:build` / `native:publish` (see `prebuild` in config/nativephp.php).
 *
 * On Apple Silicon, macOS only opens a downloaded app whose signature covers the whole app. One that has none is
 * reported as "damaged", with no way to open it from the dialog. Without an Apple Developer ID the app can still be
 * signed ad hoc, which is enough for macOS to offer "Open Anyway". This command adjusts two settings of the Electron
 * project so that a build without a certificate gets such a signature and launches:
 *
 * 1. The builder config asks for an ad hoc signature (the identity "-") unless the build names a certificate
 *    (`CSC_LINK`, `CSC_NAME`) or asks for one from the keychain (`CSC_IDENTITY_AUTO_DISCOVERY=true`). On its own,
 *    electron-builder leaves an app unsigned when it finds no certificate. Builds with a certificate are signed as
 *    before.
 * 2. The entitlements turn library validation off. An ad hoc signature comes with the hardened runtime, which only
 *    lets the app load libraries signed by the same team, and ad hoc signatures have no team, so macOS refuses to
 *    load the Electron framework and the app quits at launch. Developer ID builds don't need it, but it's harmless
 *    for them and allowed when notarising.
 *
 * NativePHP carries on with the build when this command fails, so the release workflow checks the signature of what
 * was built (.github/scripts/check-macos-signature.sh).
 */
class PrepareDesktopBuild extends Command
{
    public const DISABLE_LIBRARY_VALIDATION = 'com.apple.security.cs.disable-library-validation';

    /**
     * Added to the `mac` settings of the builder config. Its first line is how a later run recognises its own change.
     */
    public const AD_HOC_SIGNATURE = <<<'JS'
        // Added by `php artisan prism:prepare-desktop-build`: sign ad hoc unless the build has a certificate.
        ...(process.env.CSC_LINK || process.env.CSC_NAME || process.env.CSC_IDENTITY_AUTO_DISCOVERY === 'true'
            ? {}
            : { identity: '-' }),
        JS;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prism:prepare-desktop-build
        {--builder-config= : Path to the electron-builder config (defaults to the Electron project\'s)}
        {--entitlements= : Path to the macOS entitlements plist (defaults to the Electron project\'s)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Adjust the Electron build settings so macOS builds without a certificate open on Apple Silicon';

    public function handle(): int
    {
        $signsAdHoc = $this->signAdHocWithoutCertificate(
            $this->option('builder-config') ?? ElectronServiceProvider::electronPath('electron-builder.mjs'),
        );

        $loadsItsFrameworks = $this->turnLibraryValidationOff(
            $this->option('entitlements') ?? ElectronServiceProvider::electronPath('build/entitlements.mac.plist'),
        );

        return $signsAdHoc && $loadsItsFrameworks ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Make the builder config ask for an ad hoc signature when the build has no certificate.
     */
    private function signAdHocWithoutCertificate(string $path): bool
    {
        if (! is_file($path)) {
            $this->error("Builder config not found: {$path}");

            return false;
        }

        $config = (string) file_get_contents($path);

        if (str_contains($config, Str::before(self::AD_HOC_SIGNATURE, "\n"))) {
            $this->info('The builder config already signs macOS builds without a certificate ad hoc.');

            return true;
        }

        $patched = preg_replace_callback(
            '/^([ \t]*)mac:[ \t]*\{[ \t]*(\r?\n)/m',
            function (array $settings): string {
                [$opening, $indent, $newline] = $settings;

                return $opening.collect(explode("\n", self::AD_HOC_SIGNATURE))
                    ->map(fn (string $line): string => "{$indent}    {$line}{$newline}")
                    ->implode('');
            },
            $config,
            1,
            $count,
        );

        if ($count !== 1) {
            $this->error("Could not find the mac settings to update in {$path}");

            return false;
        }

        file_put_contents($path, $patched);
        $this->info('macOS builds without a certificate are now signed ad hoc.');

        return true;
    }

    /**
     * Let an ad hoc signed app load its own frameworks.
     */
    private function turnLibraryValidationOff(string $path): bool
    {
        if (! is_file($path)) {
            $this->error("Entitlements file not found: {$path}");

            return false;
        }

        $plist = (string) file_get_contents($path);

        if (str_contains($plist, self::DISABLE_LIBRARY_VALIDATION)) {
            $this->info('macOS entitlements already allow loading the app\'s own frameworks.');

            return true;
        }

        $entry = '    <key>'.self::DISABLE_LIBRARY_VALIDATION."</key>\n    <true/>\n  </dict>";
        $patched = preg_replace('#\s*</dict>#', "\n".$entry, $plist, 1, $count);

        if ($count !== 1) {
            $this->error("Could not find the <dict> to update in {$path}");

            return false;
        }

        file_put_contents($path, $patched);
        $this->info('Added '.self::DISABLE_LIBRARY_VALIDATION.' to the macOS entitlements.');

        return true;
    }
}
