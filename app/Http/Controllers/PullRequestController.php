<?php

namespace App\Http\Controllers;

use App\Actions\LoadPullRequestFiles;
use App\Actions\RefreshPullRequest;
use App\Enums\CodeChangeStatus;
use App\Enums\FindingStatus;
use App\Http\Resources\CodeChangeResource;
use App\Http\Resources\CodeQuestionResource;
use App\Http\Resources\PendingReviewCommentResource;
use App\Http\Resources\PullRequestResource;
use App\Http\Resources\ReplyDraftResource;
use App\Http\Resources\ReviewFindingResource;
use App\Http\Resources\ReviewRunResource;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Services\AppSettings;
use App\Services\Claude\PullRequestReviewPrompt;
use App\Services\ClaudeUsage;
use App\Services\Github\GithubClient;
use App\Services\Github\GithubException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Support\Header;

class PullRequestController extends Controller
{
    public function show(Request $request, PullRequest $pullRequest, AppSettings $settings, PullRequestReviewPrompt $reviewPrompt, RefreshPullRequest $refresh, LoadPullRequestFiles $loadFiles, ClaudeUsage $usage): Response
    {
        // Polls and deferred props reload the page in the background; only opening it counts as viewing it. New
        // findings that arrive while the page is open have been seen, though.
        if (! $this->isPartialReload($request)) {
            $pullRequest->markViewed();
        } elseif ($this->isReloading($request, 'findings')) {
            $pullRequest->markFindingsSeen();
        }

        // Counted the way the lists of pull requests count them, so a pull request has one number of open findings.
        $pullRequest->load(['repository', 'latestReviewRun'])->loadCount([
            'findings as open_findings_count' => fn ($query) => $query->whereNull('resolved_at')->whereIn('status', FindingStatus::open()),
        ]);

        // What is left to do comes first: the open findings, then the ones the developer dismissed, then the resolved.
        $findings = $pullRequest->findings()->with(['reviewRun:id,head_sha', 'lastSeenReviewRun:id,head_sha'])->get()->sortBy([
            fn (ReviewFinding $a, ReviewFinding $b): int => ($a->resolved_at !== null) <=> ($b->resolved_at !== null),
            fn (ReviewFinding $a, ReviewFinding $b): int => $a->status->isDismissed() <=> $b->status->isDismissed(),
            fn (ReviewFinding $a, ReviewFinding $b): int => $a->severity->rank() <=> $b->severity->rank(),
            fn (ReviewFinding $a, ReviewFinding $b): int => $a->id <=> $b->id,
        ])->values();

        return Inertia::render('pull-requests/Show', [
            'pullRequest' => [...PullRequestResource::make($pullRequest)->resolve(), 'is_conversation_current' => $pullRequest->hasCurrentConversation()],
            'bodyHtml' => $pullRequest->body_html,
            'findings' => ReviewFindingResource::collection($findings)->resolve(),
            'reviewRuns' => ReviewRunResource::collection($pullRequest->reviewRuns()->latest('id')->limit(20)->get())->resolve(),
            'pendingComments' => PendingReviewCommentResource::collection($pullRequest->pendingReviewComments()->orderBy('id')->get())->resolve(),
            'replyDrafts' => ReplyDraftResource::collection($pullRequest->replyDrafts()->latest('id')->limit(50)->get())->resolve(),
            'codeQuestions' => CodeQuestionResource::collection($pullRequest->codeQuestions()->orderBy('id')->get())->resolve(),
            'codeChanges' => CodeChangeResource::collection(
                $pullRequest->codeChanges()->where('status', '!=', CodeChangeStatus::Discarded)->latest('id')->limit(10)->get(),
            )->resolve(),
            'reviewPrompt' => $reviewPrompt->prompt($pullRequest),
            // How long a review usually takes here, shown while one is waiting or running.
            'typicalReviewDuration' => $usage->typicalReviewDuration($pullRequest->repository),
            'permissions' => [
                'can_run_review' => $settings->isClaudeConfigured(),
                'can_post_findings' => $settings->allowsPostingFindings(),
                'can_reply_to_comments' => $settings->allowsReplyingToComments(),
                'can_approve' => ! $pullRequest->is_authored_by_me,
                'can_change_code' => $settings->allowsCodeChanges() && $settings->isClaudeConfigured() && $pullRequest->repository->localCheckoutPath() !== null,
                'can_push' => $settings->allowsPushing(),
                'has_local_checkout' => $pullRequest->repository->localCheckoutPath() !== null,
            ],
            // Show the saved conversation straight away while nothing has changed on GitHub. A reload that
            // asks for the conversation (Refresh, or after posting a comment) always fetches it again.
            'conversation' => $pullRequest->hasCurrentConversation() && ! $this->isReloading($request, 'conversation')
                ? $pullRequest->conversation
                : Inertia::defer(function () use ($pullRequest, $refresh): array {
                    try {
                        return $refresh->handle($pullRequest, GithubAccount::current());
                    } catch (RequestException|ConnectionException|GithubException $exception) {
                        return ['error' => GithubClient::describeFailure($exception), 'threads' => [], 'comments' => [], 'reviews' => []];
                    }
                }),
            // Loaded only when the Files changed tab asks for it, to save GitHub API calls on large pull requests.
            'files' => Inertia::optional(function () use ($pullRequest, $loadFiles): array {
                try {
                    return ['error' => null, 'files' => $loadFiles->handle($pullRequest), 'head_sha' => $pullRequest->files_head_sha];
                } catch (RequestException|ConnectionException|GithubException $exception) {
                    return ['error' => GithubClient::describeFailure($exception), 'files' => [], 'head_sha' => null];
                }
            }),
        ]);
    }

    private function isPartialReload(Request $request): bool
    {
        return $request->hasHeader(Header::PARTIAL_ONLY) || $request->hasHeader(Header::PARTIAL_EXCEPT);
    }

    /**
     * Whether a reload of part of the page includes a prop: it asks for it by name, or for everything except others.
     */
    private function isReloading(Request $request, string $prop): bool
    {
        if ($request->hasHeader(Header::PARTIAL_ONLY)) {
            return in_array($prop, explode(',', (string) $request->header(Header::PARTIAL_ONLY)), true);
        }

        return $request->hasHeader(Header::PARTIAL_EXCEPT)
            && ! in_array($prop, explode(',', (string) $request->header(Header::PARTIAL_EXCEPT)), true);
    }
}
