<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Asks the open window to go to one of the app's pages, the way a link in it does (see resources/js/lib/desktop.ts).
 * Loading the page into the window instead would throw away what the user is writing, which only the window remembers.
 */
class PageRequested
{
    use Dispatchable;

    /**
     * @param  string  $url  A path in the app, such as "/pull-requests/7?tab=conversation".
     */
    public function __construct(public readonly string $url) {}

    /**
     * NativePHP passes on the events of this channel to the window.
     *
     * @return list<string>
     */
    public function broadcastOn(): array
    {
        return ['nativephp'];
    }
}
