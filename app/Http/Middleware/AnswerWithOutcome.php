<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells a page that sends a change on its own, such as a comment, what came of that change.
 *
 * These routes redirect back and flash a message for the page that loads next, which suits a form that reloads the
 * page. A request that asks for JSON gets the message as its answer instead, with status 422 when it's about something
 * that went wrong. So it can't be mistaken for the answer to another change, or be shown on another page.
 */
class AnswerWithOutcome
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->expectsJson() || $request->header(Header::INERTIA)) {
            return $next($request);
        }

        $session = $request->session();
        $waitingForPage = $session->only(['success', 'error']);
        $session->forget(['success', 'error']);

        $response = $next($request);

        if ($response instanceof RedirectResponse) {
            $problem = $session->pull('error');
            $response = response()->json(
                ['message' => $problem ?? $session->pull('success')],
                $problem === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        foreach ($waitingForPage as $key => $message) {
            $session->flash($key, $message);
        }

        return $response;
    }
}
