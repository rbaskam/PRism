<?php

namespace App\Listeners;

use App\Events\PageRequested;
use App\Models\Alert;
use App\Providers\NativeAppServiceProvider;
use App\Services\DesktopNotifier;
use Native\Desktop\Events\Notifications\NotificationClicked;
use Native\Desktop\Facades\Shell;
use Native\Desktop\Facades\Window;
use Native\Desktop\Windows\Window as NativeWindow;

/**
 * Opens the alert behind a desktop notification when the user clicks it, the same as opening it under the bell in
 * the header: the alert is marked as read, and the app goes to where it happened, e.g. a pull request's AI findings
 * or its conversation. An alert about something outside the app (an issue, a release…) opens on github.com.
 *
 * This listener must stay synchronous: it runs inside the PHP server request Electron makes,
 * so url() points at the desktop app rather than APP_URL.
 */
class OpenNotificationTarget
{
    public function handle(NotificationClicked $event): void
    {
        if (! str_starts_with($event->reference, DesktopNotifier::ALERT_REFERENCE)) {
            return;
        }

        $alert = Alert::find((int) str($event->reference)->after(DesktopNotifier::ALERT_REFERENCE)->toString());

        if ($alert === null) {
            return;
        }

        $alert->markAsRead();

        if ($alert->url === null) {
            return;
        }

        if (! str_starts_with($alert->url, '/')) {
            Shell::openExternal($alert->url);

            return;
        }

        $isWindowOpen = collect(Window::all())->contains(fn (NativeWindow $window): bool => $window->getId() === NativeAppServiceProvider::MAIN_WINDOW);
        NativeAppServiceProvider::openMainWindow();

        if ($isWindowOpen) {
            PageRequested::dispatch($alert->url);
        } else {
            Window::get(NativeAppServiceProvider::MAIN_WINDOW)->url(url($alert->url));
        }
    }
}
