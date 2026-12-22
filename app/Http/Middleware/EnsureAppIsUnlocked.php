<?php

namespace App\Http\Middleware;

use App\Services\AppLock;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows the lock screen when the app lock is on and this session hasn't been unlocked,
 * or has been idle for longer than the auto-lock time.
 */
class EnsureAppIsUnlocked
{
    public function __construct(private readonly AppLock $appLock) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if ($this->appLock->isLocked($session)) {
            $justLocked = $this->appLock->wasUnlocked($session);
            $this->appLock->lock($session);

            // Pages the user saw before the lock stay in the window's history; this makes them unreadable, so going
            // back reloads them from the server, which shows the lock screen.
            if ($justLocked) {
                Inertia::clearHistory();
            }

            if ($request->expectsJson() && ! $request->header(Header::INERTIA)) {
                return response()->json(['message' => 'The app is locked.'], Response::HTTP_LOCKED);
            }

            // Unlocking returns to this page. A background request is for the page that's open.
            if ($request->isMethod('GET')) {
                $session->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('lock.show');
        }

        if (! $this->isBackgroundRequest($request)) {
            $this->appLock->recordActivity($session);
        }

        return $next($request);
    }

    /**
     * Polls and deferred props reload part of a page without the user doing anything, so they don't count as activity.
     */
    private function isBackgroundRequest(Request $request): bool
    {
        return $request->hasHeader(Header::PARTIAL_ONLY);
    }
}
