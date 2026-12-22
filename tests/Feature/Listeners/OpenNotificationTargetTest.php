<?php

use App\Events\PageRequested;
use App\Models\Alert;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Native\Desktop\Events\EventWatcher;
use Native\Desktop\Events\Notifications\NotificationClicked;
use Native\Desktop\Facades\Shell;

beforeEach(function () {
    config(['nativephp-internal.api_url' => 'http://native.test/api/']);
});

it('marks the alert as read and has the open window go to it when its desktop notification is clicked', function () {
    Http::fake([
        'native.test/api/window/all' => Http::response([['id' => 'main']]),
        'native.test/api/*' => Http::response(),
    ]);
    app(EventWatcher::class)->register();
    $alert = Alert::factory()->create(['url' => '/pull-requests/7?tab=findings']);

    event(new NotificationClicked("alert:{$alert->id}", '{}'));

    expect($alert->fresh()->read_at)->not->toBeNull()
        // Never window/url: loading the page into the window would lose what the user is writing there.
        ->and(Http::recorded()->map(fn (array $exchange): string => $exchange[0]->url())->all())->toBe([
            'http://native.test/api/window/all',
            'http://native.test/api/window/open',
            'http://native.test/api/broadcast',
        ]);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://native.test/api/broadcast'
        && json_decode($request->body(), true) === ['event' => '\\App\\Events\\PageRequested', 'payload' => ['url' => '/pull-requests/7?tab=findings']]);
});

it('loads the alert into a new window when the last one was closed', function () {
    URL::forceRootUrl('http://127.0.0.1:8100');
    Http::fake([
        'native.test/api/window/all' => Http::response([]),
        'native.test/api/window/get/main' => Http::response(['id' => 'main']),
        'native.test/api/*' => Http::response(),
    ]);
    Event::fake([PageRequested::class]);
    $alert = Alert::factory()->create(['url' => '/pull-requests/7?tab=findings']);

    event(new NotificationClicked("alert:{$alert->id}", '{}'));

    Event::assertNotDispatched(PageRequested::class);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://native.test/api/window/url'
        && $request['id'] === 'main'
        && $request['url'] === 'http://127.0.0.1:8100/pull-requests/7?tab=findings');
});

it('marks the alert as read and opens it on github.com when it is about something outside the app', function () {
    $shell = Shell::fake();
    $alert = Alert::factory()->create(['url' => 'https://github.com/acme/other/issues/3']);

    event(new NotificationClicked("alert:{$alert->id}", '{}'));

    expect($alert->fresh()->read_at)->not->toBeNull();
    $shell->assertOpenedExternal('https://github.com/acme/other/issues/3');
});

it('marks an alert that links nowhere as read without opening anything', function () {
    Http::fake(['*/api/*' => Http::response()]);
    $alert = Alert::factory()->create(['url' => null]);

    event(new NotificationClicked("alert:{$alert->id}", '{}'));

    expect($alert->fresh()->read_at)->not->toBeNull();
    Http::assertNothingSent();
});

it('ignores a click on a desktop notification that has no alert', function (string $reference) {
    Http::fake(['*/api/*' => Http::response()]);
    $alert = Alert::factory()->create();

    event(new NotificationClicked($reference, '{}'));

    expect($alert->fresh()->read_at)->toBeNull();
    Http::assertNothingSent();
})->with([
    'a notification that is not an alert' => 'ad8f1c',
    'an alert that has since been deleted' => 'alert:999999',
]);
