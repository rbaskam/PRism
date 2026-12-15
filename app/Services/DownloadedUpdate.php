<?php

namespace App\Services;

/**
 * The update the desktop shell has finished downloading, read from the files its updater (electron-updater) keeps.
 *
 * The shell also announces a finished download with an event, but it starts looking for updates before the app
 * is listening, so a quick download is announced to nobody. The files say the same thing whenever they are read:
 * the updater writes `pending/update-info.json` once the download is complete and has passed its checks.
 */
class DownloadedUpdate
{
    /**
     * A download whose file hasn't grown for this long was cut off, e.g. by quitting the app in the middle of it.
     */
    public const STALLED_AFTER_SECONDS = 120;

    /**
     * @param  string  $settingsPath  The app-update.yml the build puts beside the app, which names the updater's folder.
     * @param  string|null  $cachePath  The folder that holds the updater's folder, or null for this computer's usual one.
     */
    public function __construct(
        private readonly string $settingsPath,
        private readonly ?string $cachePath = null,
    ) {}

    /**
     * The version that is downloaded and waiting to be installed, if any. It is not necessarily newer than the
     * one running: the updater keeps the last download after installing it.
     */
    public function version(): ?string
    {
        $folder = $this->pendingFolder();

        if ($folder === null || ! is_file($folder.'/update-info.json')) {
            return null;
        }

        $fileName = json_decode((string) file_get_contents($folder.'/update-info.json'), true)['fileName'] ?? null;

        if (! is_string($fileName) || ! is_file($folder.'/'.basename($fileName))) {
            return null;
        }

        // Downloads are named after the release: PRism-1.2.3-arm64.zip, PRism-1.2.3-setup.exe.
        return preg_match('/-(\d+\.\d+\.\d+)[-.]/', $fileName, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Whether the desktop shell is downloading a release right now. The updater writes a download to a file whose
     * name starts with "temp-", and gives it its real name once it is complete.
     */
    public function isDownloading(): bool
    {
        $folder = $this->pendingFolder();

        if ($folder === null || ! is_dir($folder)) {
            return false;
        }

        foreach (scandir($folder) ?: [] as $fileName) {
            if (str_starts_with($fileName, 'temp-') && filemtime($folder.'/'.$fileName) >= now()->subSeconds(self::STALLED_AFTER_SECONDS)->timestamp) {
                return true;
            }
        }

        return false;
    }

    private function pendingFolder(): ?string
    {
        if (! is_file($this->settingsPath)) {
            return null;
        }

        if (preg_match('/^updaterCacheDirName:\s*(\S+)\s*$/m', (string) file_get_contents($this->settingsPath), $matches) !== 1) {
            return null;
        }

        $cachePath = $this->cachePath ?? $this->usualCachePath();

        return $cachePath === null ? null : $cachePath.'/'.basename($matches[1]).'/pending';
    }

    /**
     * Where electron-updater keeps its downloads on this computer.
     */
    private function usualCachePath(): ?string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE') ?: null;

        return match (PHP_OS_FAMILY) {
            'Windows' => getenv('LOCALAPPDATA') ?: ($home === null ? null : $home.'/AppData/Local'),
            'Darwin' => $home === null ? null : $home.'/Library/Caches',
            default => getenv('XDG_CACHE_HOME') ?: ($home === null ? null : $home.'/.cache'),
        };
    }
}
