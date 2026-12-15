<?php

namespace App\Listeners;

use App\Services\AppSettings;
use App\Services\UpdateChecker;
use Illuminate\Console\Events\CommandStarting;

/**
 * Keeps the desktop shell from downloading new versions by itself when the user chose to start downloads themselves
 * (Settings → About).
 *
 * The shell asks for its settings when the app starts, by running `native:config`. With the updater on, it then
 * looks for a new release straight away and downloads what it finds. So it is told the updater is off: the app looks
 * for releases instead, and asks the shell to download one only when the user says so.
 *
 * Only the answer to the shell changes. The app still knows it is a copy that installs its own updates.
 */
class LetUserStartUpdateDownloads
{
    public function __construct(
        private readonly AppSettings $settings,
        private readonly UpdateChecker $updates,
    ) {}

    public function handle(CommandStarting $event): void
    {
        if ($event->command !== 'native:config') {
            return;
        }

        // A first launch has no database yet. The setting is at its default then, which is to download.
        $shellLooksAtLaunch = rescue(fn (): bool => $this->shellLooksAtLaunch(), true, report: false);

        if (! $shellLooksAtLaunch) {
            config(['nativephp.updater.enabled' => false]);
        }
    }

    /**
     * The shell also has to look when a version the user downloaded is still waiting to be installed, e.g. after
     * the app was force quit. It can only restart to install a download it has seen since it started.
     */
    private function shellLooksAtLaunch(): bool
    {
        return $this->settings->downloadsUpdatesAutomatically() || $this->updates->readyVersion() !== null;
    }
}
