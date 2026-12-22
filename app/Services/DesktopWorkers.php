<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Native\Desktop\DataObjects\QueueConfig;
use Native\Desktop\Facades\QueueWorker;

/**
 * The desktop app's queue workers: the ones in config/prism.php, and the review runners the user chose beyond the
 * first.
 *
 * NativePHP can start workers itself, from config/nativephp.php, but it asks for them on every web request. The
 * desktop shell sends one when its window closes, so quitting, or restarting to update, started a worker just after
 * the others had been stopped. Nothing ever stopped that one: it went on taking jobs with the old version's code. So
 * that list is empty, and PRism starts its workers when it launches.
 */
class DesktopWorkers
{
    public function __construct(private readonly ReviewRunners $reviewRunners) {}

    /**
     * Start every worker that isn't running. Starting one that already is does nothing.
     */
    public function start(): void
    {
        foreach (QueueConfig::fromConfigArray(config('prism.queue_workers')) as $worker) {
            QueueWorker::up($worker);
        }

        $this->reviewRunners->start();
    }

    /**
     * Stop workers that an earlier launch left running, once they finish the job they're on. Call it before start():
     * a worker stops when the signal changes after it started. Workers of this launch that are already up, because
     * the window is being opened again, stop as well, and the desktop shell starts those again a second later.
     */
    public function stopLeftovers(): void
    {
        // The app has to open even when the signal can't be sent, e.g. because the database is busy.
        rescue(fn (): int => Artisan::call('queue:restart'));
    }
}
