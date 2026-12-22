<?php

use App\Services\DesktopWorkers;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Native\Desktop\DataObjects\QueueConfig;
use Native\Desktop\Facades\QueueWorker;
use Native\Desktop\NativeServiceProvider;

/**
 * Run a queue worker until it stops by itself, at the latest when it finds no jobs, and return why it stopped.
 */
function reasonWorkerStops(): ?WorkerStopReason
{
    $reason = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$reason): void {
        $reason = $event->reason;
    });

    app('queue.worker')
        ->setCache(Cache::store())
        ->daemon('database', 'default', new WorkerOptions(memory: PHP_INT_MAX, sleep: 0, stopWhenEmpty: true));

    return $reason;
}

it('stops a worker that was already running when PRism launched', function () {
    Event::listen(Looping::class, function (): void {
        app(DesktopWorkers::class)->stopLeftovers();
    });

    expect(reasonWorkerStops())->toBe(WorkerStopReason::ReceivedRestartSignal);
});

it('keeps the workers running that start after that', function () {
    app(DesktopWorkers::class)->stopLeftovers();

    expect(reasonWorkerStops())->toBe(WorkerStopReason::QueueEmpty);
});

it('lets PRism open when leftover workers can\'t be told to stop', function () {
    Artisan::partialMock()->shouldReceive('call')->with('queue:restart')->andThrow(new RuntimeException('database is locked'));

    app(DesktopWorkers::class)->stopLeftovers();
})->throwsNoExceptions();

it('starts no worker on a web request, such as the one sent when the window closes as PRism quits', function () {
    $workers = QueueWorker::fake();

    // What NativePHP does on every web request, before the app handles it.
    (fn () => $this->fireUpQueueWorkers())->call(app()->getProvider(NativeServiceProvider::class));

    expect($workers->ups)->toBe([]);
});

it('starts workers that aren\'t running again within a minute, in the desktop app', function (bool $isDesktopApp, array $started) {
    config(['nativephp-internal.running' => $isDesktopApp]);
    $workers = QueueWorker::fake();
    $check = collect(app(Schedule::class)->events())->first(fn (ScheduledEvent $event): bool => $event->description === 'start-desktop-workers');

    if ($check->isDue(app()) && $check->filtersPass(app())) {
        $check->run(app());
    }

    expect(array_map(fn (QueueConfig $worker): string => $worker->alias, $workers->ups))->toBe($started);
})->with([
    'desktop app' => [true, ['default', 'reviews', 'reviews-2']],
    'web version' => [false, []],
]);
