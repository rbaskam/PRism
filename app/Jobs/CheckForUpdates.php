<?php

namespace App\Jobs;

use App\Services\AppSettings;
use App\Services\DesktopNotifier;
use App\Services\UpdateChecker;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Looks for a newer PRism release on GitHub and lets the user know once per new version. A copy that installs
 * updates by itself downloads it, unless the user chose to start downloads themselves. Every check asks for the
 * download again, which does nothing once it's there: one that was cut off would otherwise wait for the next launch.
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
        } catch (ConnectionException|RequestException) {
            // Offline, or GitHub refuses for now: the next check is soon.
            return;
        }

        if ($latest === null || ! $updates->updateIsAvailable()) {
            return;
        }

        $updates->downloadInBackground();

        if ($settings->get(self::NOTIFIED_VERSION) === $latest['version']) {
            return;
        }

        // The sidebar offers the version either way. One that's ready to install was already asked for.
        if ($settings->sendsDesktopNotifications() && $updates->readyVersion() !== $latest['version']) {
            $notifier->send(config('app.name').' '.$latest['version'].' is available', match (true) {
                $updates->downloadsAutomatically() => 'It downloads in the background and is installed when you quit '.config('app.name').'.',
                $updates->installsUpdates() => 'Open Settings → About to download and install it.',
                default => 'Open Settings → About to download it.',
            });
        }

        $settings->set(self::NOTIFIED_VERSION, $latest['version']);
    }
}
