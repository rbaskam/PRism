<?php

use App\Actions\FailInterruptedReviewRuns;
use App\Actions\RestartAppIfServerStopped;
use App\Jobs\CheckForUpdates;
use App\Jobs\CleanUpWorktrees;
use App\Jobs\PollNotifications;
use App\Jobs\SyncGithub;
use App\Models\Alert;
use App\Models\GithubAccount;
use App\Services\DesktopWorkers;
use App\Services\UpdateChecker;
use Illuminate\Support\Facades\Schedule;

/*
 * NativePHP runs `schedule:run` every minute and stops a run after 60 seconds,
 * so scheduled work only dispatches jobs for the queue workers.
 */
$githubIsConnected = fn (): bool => GithubAccount::query()->exists();

Schedule::job(new PollNotifications)->everyMinute()->when($githubIsConnected);
Schedule::job(new SyncGithub)->everyFiveMinutes()->when($githubIsConnected);
// Every six hours, counted from the last check: at fixed hours, a computer asleep or closed at each would never check.
Schedule::job(new CheckForUpdates)->everyFifteenMinutes()->when(fn (): bool => app(UpdateChecker::class)->isDue());

// NativePHP doesn't restart the app's web server if it stops, so relaunch the app when it has.
// The callback returns nothing: the scheduler counts a callback that returns false as failed and logs an error.
Schedule::call(function (): void {
    app(RestartAppIfServerStopped::class)->handle();
})
    ->everyMinute()
    ->name('restart-app-if-server-stopped')
    ->when(fn (): bool => (bool) config('nativephp-internal.running'));
// NativePHP gives up on a worker that is slow to start, e.g. during a virus scan. Without it PRism wouldn't sync or
// review until the next launch, so start any worker that isn't running.
Schedule::call(function (): void {
    app(DesktopWorkers::class)->start();
})
    ->everyMinute()
    ->name('start-desktop-workers')
    ->when(fn (): bool => (bool) config('nativephp-internal.running'));
// A review left running when PRism quit would otherwise show as reviewing until the queue gives up on it.
Schedule::call(function (): void {
    app(FailInterruptedReviewRuns::class)->handle();
})
    ->everyMinute()
    ->name('fail-interrupted-review-runs');
// Worktrees, branches and refs left behind when PRism quit while Claude was working. Runs git, so it's a queued job.
Schedule::job(new CleanUpWorktrees)->hourly();
// The clean-ups run every hour, not once a day: the scheduler only runs while PRism is open and doesn't catch up on a
// run it missed, and PRism is rarely open at midnight UTC.
Schedule::command('model:prune', ['--model' => [Alert::class]])->hourly();
// A sync that fails, e.g. while offline, is kept as a failed job to help with a bug report. Nothing ever retries them.
Schedule::command('queue:prune-failed', ['--hours' => 24 * 7])->hourly();
