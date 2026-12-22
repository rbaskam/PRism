<?php

use App\Models\Alert;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Native\Desktop\Events\Notifications\NotificationClicked;
use Native\Desktop\Facades\Shell;
use Native\Desktop\Facades\Window;
use Native\Desktop\Windows\Window as NativeWindow;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('marks the alert as read and opens it in the app when its desktop notification is clicked', function () {
    URL::forceRootUrl('http://127.0.0.1:8100');
    Http::fake(['*/api/window/*' => Http::response()]);
    $windows = Window::fake()->alwaysReturnWindows([new NativeWindow('main')]);
    $alert = Alert::factory()->create(['url' => '/pull-requests/7?tab=findings']);

    event(new NotificationClicked("alert:{$alert->id}", '{}'));

    expect($alert->fresh()->read_at)->not->toBeNull();
    $windows->assertOpened('main');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/window/url')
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
