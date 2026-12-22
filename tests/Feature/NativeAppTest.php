<?php

use App\Jobs\SyncGithub;
use App\Models\Alert;
use App\Providers\NativeAppServiceProvider;
use App\Services\AppSettings;
use App\Services\DesktopNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Native\Desktop\DataObjects\QueueConfig;
use Native\Desktop\Events\Notifications\NotificationClicked;
use Native\Desktop\Facades\QueueWorker;
use Native\Desktop\Facades\Window;
use Native\Desktop\Fakes\QueueWorkerFake;
use Native\Desktop\Windows\Window as NativeWindow;

beforeEach(function () {
    config(['nativephp-internal.api_url' => 'http://native.test/api/']);
    Http::preventStrayRequests();
    Http::fake(['native.test/api/*' => Http::response()]);
    Queue::fake();
    $this->queueWorkers = QueueWorker::fake();
    Window::fake()->alwaysReturnWindows([new NativeWindow(NativeAppServiceProvider::MAIN_WINDOW)]);
});

it('syncs with GitHub when the app starts', function () {
    onboardedAccount();

    app(NativeAppServiceProvider::class)->boot();

    Queue::assertPushed(SyncGithub::class);
});

it('starts a worker per queue when the app starts, and the review runners the user chose beyond the first', function () {
    app(AppSettings::class)->set(AppSettings::REVIEW_RUNNERS, 3);

    app(NativeAppServiceProvider::class)->boot();

    expect(collect($this->queueWorkers->ups)->map(fn (QueueConfig $config): array => [$config->alias, $config->queuesToConsume, $config->timeout])->all())->toBe([
        ['default', ['default'], 600],
        ['reviews', ['reviews'], 1800],
        ['reviews-2', ['reviews'], 1800],
        ['reviews-3', ['reviews'], 1800],
    ]);
});

it('tells workers left by an earlier launch to stop before it starts its own, which would stop too otherwise', function () {
    $workers = new class extends QueueWorkerFake
    {
        /** @var array<int, bool> */
        public array $startedAfterSignal = [];

        public function up(string|QueueConfig $config): void
        {
            $this->startedAfterSignal[] = Cache::has('illuminate:queue:restart');
        }
    };
    QueueWorker::swap($workers);

    app(NativeAppServiceProvider::class)->boot();

    expect($workers->startedAfterSignal)->not->toBeEmpty()->not->toContain(false);
});

it('waits for GitHub to be connected before syncing', function () {
    app(NativeAppServiceProvider::class)->boot();

    Queue::assertNotPushed(SyncGithub::class);
});

it('keeps links from opening new app windows or taking the window to another site', function () {
    $window = new NativeWindow(NativeAppServiceProvider::MAIN_WINDOW);
    Window::fake()->alwaysReturnWindows([$window]);

    app(NativeAppServiceProvider::class)->boot();

    expect($window->toArray())
        ->suppressNewWindows->toBeTrue()
        ->preventLeaveDomain->toBeTrue();
});

it('turns developer tools off in release builds', function (string $environment, bool $devTools) {
    app()->detectEnvironment(fn (): string => $environment);
    $window = new NativeWindow(NativeAppServiceProvider::MAIN_WINDOW);
    Window::fake()->alwaysReturnWindows([$window]);

    app(NativeAppServiceProvider::class)->boot();

    expect($window->toArray()['webPreferences'])->toBe(['devTools' => $devTools]);
})->with([
    'release build' => ['production', false],
    'running from source' => ['local', true],
]);

it('keeps function arguments such as tokens out of stack traces', function () {
    expect(app(NativeAppServiceProvider::class)->phpIni())->toHaveKey('zend.exception_ignore_args', '1');
});

it('opens the window from a notification the same way as when the app starts', function () {
    $window = new NativeWindow(NativeAppServiceProvider::MAIN_WINDOW);
    Window::fake()->alwaysReturnWindows([$window]);
    $alert = Alert::factory()->create(['url' => '/pull-requests/7']);

    event(new NotificationClicked(DesktopNotifier::ALERT_REFERENCE.$alert->id, '{}'));

    expect($window->toArray())
        ->minWidth->toBe(960)
        ->minHeight->toBe(640)
        ->suppressNewWindows->toBeTrue()
        ->preventLeaveDomain->toBeTrue();
});
