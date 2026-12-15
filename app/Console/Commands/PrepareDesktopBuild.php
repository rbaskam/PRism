<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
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
 *    electron-builder leaves an app unsigned when it finds no certificate. Those three kinds of build are signed
 *    as before. A build that sets none of them no longer looks in the keychain for a certificate, so an app is
 *    never left unsigned because none was found. (electron-builder reads "-" as part of a certificate's name
 *    first, so it still signs with a keychain certificate that has a hyphen in its name.)
 * 2. The entitlements turn library validation off. An ad hoc signature comes with the hardened runtime, which only
 *    lets the app load libraries signed by the same team, and ad hoc signatures have no team, so macOS refuses to
 *    load the Electron framework and the app quits at launch. A self-signed certificate has no team either, so a
 *    build signed with one needs it too. Developer ID builds don't need it, but it's harmless for them and allowed
 *    when notarising.
 *
 * NativePHP carries on with the build when this command fails, so the release workflow checks the signature of what
 * was built (.github/scripts/check-macos-signature.sh).
 */
class PrepareDesktopBuild extends Command
{
    public const DISABLE_LIBRARY_VALIDATION = 'com.apple.security.cs.disable-library-validation';

    /**
     * Added to the `mac` settings of the builder config. Its first and last line are how a later run recognises what
     * this command added (see OWN_CHANGE).
     */
    public const AD_HOC_SIGNATURE = <<<'JS'
        // Added by `php artisan prism:prepare-desktop-build`: sign ad hoc unless the build has a certificate.
        ...(process.env.CSC_LINK || process.env.CSC_NAME || process.env.CSC_IDENTITY_AUTO_DISCOVERY === 'true'
            ? {}
            : { identity: '-' }),
        // End of what `php artisan prism:prepare-desktop-build` added.
        JS;

    /**
     * What an earlier run added to the builder config. Every run replaces it, so a change to the rule above also
     * reaches an Electron project that was prepared before.
     */
    private const OWN_CHANGE = '/^[ \t]*\/\/ Added by `php artisan prism:prepare-desktop-build`.*?\/\/ End of what `php artisan prism:prepare-desktop-build` added\.[ \t]*\r?\n/ms';

    /**
     * The line that opens the `mac` settings, with its indentation and its line ending.
     */
    private const MAC_SETTINGS = '/^([ \t]*)mac:[ \t]*\{[ \t]*(\r?\n)/m';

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
     *
     * The rule goes directly under the line that opens the `mac` settings, in place of the one an earlier run added.
     * A config with no such line, or with several, is left alone: there is no telling where the rule belongs.
     */
    private function signAdHocWithoutCertificate(string $path): bool
    {
        if (! is_file($path)) {
            $this->error("Builder config not found: {$path}");

            return false;
        }

        $config = (string) file_get_contents($path);
        $unprepared = (string) preg_replace(self::OWN_CHANGE, '', $config);

        if (preg_match_all(self::MAC_SETTINGS, $unprepared, $macSettings, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== 1) {
            $this->error('Found '.count($macSettings)." `mac: {` lines in {$path}, expected one");

            return false;
        }

        [[$opening, $offset], [$indent], [$newline]] = $macSettings[0];

        $rule = collect(explode("\n", self::AD_HOC_SIGNATURE))
            ->map(fn (string $line): string => "{$indent}    {$line}{$newline}")
            ->implode('');

        $prepared = substr_replace($unprepared, $rule, $offset + strlen($opening), 0);

        if ($prepared === $config) {
            $this->info('The builder config already signs macOS builds without a certificate ad hoc.');

            return true;
        }

        file_put_contents($path, $prepared);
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
