<?php

namespace App\Http\Controllers;

use App\Actions\QueuePullRequestReview;
use App\Enums\ClaudeEffort;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Starts and cancels AI reviews of pull requests.
 */
class ReviewRunController extends Controller
{
    public function store(Request $request, PullRequest $pullRequest, AppSettings $settings, QueuePullRequestReview $queueReview): RedirectResponse
    {
        $request->validate(self::optionRules());

        if (! $settings->isClaudeConfigured()) {
            return back()->with('error', 'Connect Claude in Settings → Claude to run AI reviews.');
        }

        $run = $queueReview->handle($pullRequest, $request->enum('effort', ClaudeEffort::class), $request->boolean('ultracode'));

        return back()->with('success', $run->wasRecentlyCreated
            ? 'AI review started. You can keep working while Claude reviews.'
            : 'An AI review is already running for this pull request.');
    }

    /**
     * Start AI reviews of several pull requests at once, e.g. the ones selected in a list. They're queued in the order
     * given, so Claude starts them top to bottom, and the ones already being reviewed are left as they are.
     */
    public function bulkStore(Request $request, AppSettings $settings, QueuePullRequestReview $queueReview): RedirectResponse
    {
        $validated = $request->validate([
            'pull_request_ids' => ['required', 'array', 'min:1'],
            'pull_request_ids.*' => ['integer', 'distinct'],
            ...self::optionRules(),
        ]);

        if (! $settings->isClaudeConfigured()) {
            return back()->with('error', 'Connect Claude in Settings → Claude to run AI reviews.');
        }

        /** @var list<int> $ids */
        $ids = array_map(intval(...), $validated['pull_request_ids']);

        $effort = $request->enum('effort', ClaudeEffort::class);
        $ultracode = $request->boolean('ultracode');

        $runs = PullRequest::query()
            ->withoutCachedContent()
            ->with('repository')
            ->whereKey($ids)
            ->get()
            ->sortBy(fn (PullRequest $pullRequest): int|false => array_search($pullRequest->id, $ids, true))
            ->map(fn (PullRequest $pullRequest): ReviewRun => $queueReview->handle($pullRequest, $effort, $ultracode));

        if ($runs->isEmpty()) {
            return back()->with('error', 'Those pull requests are no longer listed. Sync with GitHub and try again.');
        }

        $started = $runs->filter(fn (ReviewRun $run): bool => $run->wasRecentlyCreated)->count();

        return back()->with('success', self::bulkStartedMessage($started, $runs->count() - $started));
    }

    /**
     * Stop a review that hasn't finished. The worker stops Claude within a second or two. A run left behind when PRism
     * quit has no worker, so this is also how the user clears it straight away.
     */
    public function cancel(ReviewRun $reviewRun): RedirectResponse
    {
        if (! $reviewRun->status->isActive()) {
            return back();
        }

        $reviewRun->cancel();

        return back()->with('success', 'AI review cancelled.');
    }

    /**
     * What the user may pick each time they start a review. Without an effort it's the one in Settings → Claude.
     *
     * @return array<string, list<mixed>>
     */
    private static function optionRules(): array
    {
        return [
            'effort' => ['nullable', Rule::enum(ClaudeEffort::class)],
            'ultracode' => ['boolean'],
        ];
    }

    /**
     * "AI reviews started for 3 pull requests. 1 already had one running.", or why none were started.
     */
    private static function bulkStartedMessage(int $started, int $alreadyRunning): string
    {
        if ($started === 0) {
            return $alreadyRunning === 1
                ? 'That pull request already has an AI review running.'
                : 'Those pull requests already have AI reviews running.';
        }

        $message = $started === 1
            ? 'AI review started for 1 pull request.'
            : "AI reviews started for {$started} pull requests. Claude reviews them in the background.";

        return $alreadyRunning > 0 ? "{$message} {$alreadyRunning} already had one running." : $message;
    }
}
