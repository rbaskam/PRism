<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Native\Desktop\Facades\AutoUpdater;

/**
 * Checks the project's GitHub releases for a newer version than the one running.
 */
class UpdateChecker
{
    public const LATEST_RELEASE = 'updates.latest_release';

    public const CHECKED_AT = 'updates.checked_at';

    public const LAST_SEEN_VERSION = 'updates.last_seen_version';

    public function __construct(
        private readonly AppSettings $settings,
        private readonly DownloadedUpdate $downloaded,
    ) {}

    public function currentVersion(): string
    {
        return ltrim((string) config('prism.version'), 'v');
    }

    /**
     * Fetch the latest release from GitHub and remember it.
     *
     * @return array{version: string, name: string, url: string, download_url: string, notes: string, published_at: ?string}|null
     */
    public function check(): ?array
    {
        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
                ->connectTimeout(5)
                ->timeout(15)
                ->get('https://api.github.com/repos/'.config('prism.repository').'/releases/latest');
        } catch (ConnectionException) {
            return $this->latestRelease();
        }

        $this->settings->set(self::CHECKED_AT, now()->toIso8601String());

        if ($response->notFound()) {
            $this->settings->set(self::LATEST_RELEASE, null);

            return null;
        }

        $release = $response->throw()->json();
        $latest = [
            'version' => ltrim($release['tag_name'], 'v'),
            'name' => $release['name'] ?: $release['tag_name'],
            'url' => $release['html_url'],
            'download_url' => $this->downloadUrlFor($release['assets'] ?? []) ?? $release['html_url'],
            'notes' => (string) ($release['body'] ?? ''),
            'published_at' => $release['published_at'] ?? null,
        ];

        $this->settings->set(self::LATEST_RELEASE, $latest);

        return $latest;
    }

    /**
     * The release found by the last check, if any.
     *
     * @return array{version: string, name: string, url: string, download_url: string, notes: string, published_at: ?string}|null
     */
    public function latestRelease(): ?array
    {
        return $this->settings->get(self::LATEST_RELEASE);
    }

    public function updateIsAvailable(): bool
    {
        $latest = $this->latestRelease();

        return $latest !== null && version_compare($latest['version'], $this->currentVersion(), '>');
    }

    /**
     * Whether this copy of the app installs new releases by itself: an installed copy that was built with the
     * updater (see `updater` in config/nativephp.php). The desktop shell never updates an app run from source.
     */
    public function installsUpdates(): bool
    {
        return (bool) config('nativephp.updater.enabled')
            && (bool) config('nativephp-internal.running')
            && app()->isProduction();
    }

    /**
     * Have the desktop shell look for the new release now. It downloads it in the background and installs it when
     * the user quits. On its own the shell only looks when the app starts, and the app is often left open for days.
     */
    public function downloadInBackground(): void
    {
        if (! $this->installsUpdates()) {
            return;
        }

        rescue(fn () => AutoUpdater::checkForUpdates());
    }

    /**
     * The newer version this copy has finished downloading, which it installs when the app quits or restarts.
     */
    public function readyVersion(): ?string
    {
        if (! $this->installsUpdates()) {
            return null;
        }

        $version = $this->downloaded->version();

        return $version !== null && version_compare($version, $this->currentVersion(), '>') ? $version : null;
    }

    /**
     * Have the desktop shell close the app, install the downloaded version and open the app again.
     */
    public function restartAndInstall(): void
    {
        AutoUpdater::quitAndInstall();
    }

    /**
     * The version whose "What's new" notes the user hasn't seen yet. A fresh install has nothing to announce.
     */
    public function unseenVersion(): ?string
    {
        $current = $this->currentVersion();
        $lastSeen = $this->settings->get(self::LAST_SEEN_VERSION);

        if ($lastSeen === null) {
            $this->markVersionSeen();

            return null;
        }

        return version_compare($current, (string) $lastSeen, '>') ? $current : null;
    }

    public function markVersionSeen(): void
    {
        $this->settings->set(self::LAST_SEEN_VERSION, $this->currentVersion());
    }

    /**
     * Pick the installer for this computer from the release assets.
     *
     * @param  list<array{name: string, browser_download_url: string}>  $assets
     */
    private function downloadUrlFor(array $assets): ?string
    {
        $architecture = in_array(strtolower(php_uname('m')), ['arm64', 'aarch64'], true) ? 'arm64' : 'x64';

        $candidates = collect($assets)->filter(fn (array $asset): bool => match (PHP_OS_FAMILY) {
            'Darwin' => str_ends_with($asset['name'], '.dmg'),
            'Windows' => str_ends_with($asset['name'], '.exe'),
            default => str_ends_with($asset['name'], '.AppImage'),
        });

        $match = $candidates->first(fn (array $asset): bool => str_contains($asset['name'], $architecture)) ?? $candidates->first();

        return $match['browser_download_url'] ?? null;
    }
}
