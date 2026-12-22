<?php

namespace App\Jobs;

use App\Services\AppSettings;
use App\Services\DesktopNotifier;
use App\Services\UpdateChecker;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;

/**
 * Looks for a newer PRism release on GitHub and lets the user know once per new version. A copy that installs
 * updates by itself starts downloading it then, unless the user chose to start downloads themselves.
 */
class CheckForUpdates implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const NOTIFIED_VERSION = 'updates.notified_version';

    public int $uniqueFor = 300;

    public function handle(UpdateChecker $updates, DesktopNotifier $notifier, AppSettings $settings): void
    {
        try {
            $latest = $updates->check();
        } catch (ConnectionException) {
            // Offline: the next check is soon.
            return;
        }

        if ($latest === null || ! $updates->updateIsAvailable()) {
            return;
        }

        if ($settings->get(self::NOTIFIED_VERSION) === $latest['version']) {
            return;
        }

        $updates->downloadInBackground();

        $notifier->send(config('app.name').' '.$latest['version'].' is available', match (true) {
            $updates->downloadsAutomatically() => 'It downloads in the background and is installed when you quit '.config('app.name').'.',
            $updates->installsUpdates() => 'Open Settings → About to download and install it.',
            default => 'Open Settings → About to download it.',
        });
        $settings->set(self::NOTIFIED_VERSION, $latest['version']);
    }
}
