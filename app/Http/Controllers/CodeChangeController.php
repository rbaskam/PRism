<?php

namespace App\Http\Controllers;

use App\Enums\CodeChangeStatus;
use App\Enums\CodeChangeTarget;
use App\Jobs\MakeCodeChanges;
use App\Jobs\PushCodeChange;
use App\Jobs\RemoveCodeChangeWorktree;
use App\Models\CodeChange;
use App\Models\PullRequest;
use App\Services\AppSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Fix with Claude": Claude changes the code in a worktree, the user reviews the diff, then pushes or discards it.
 */
class CodeChangeController extends Controller
{
    public function store(Request $request, PullRequest $pullRequest, AppSettings $settings): RedirectResponse
    {
        $checkout = $pullRequest->repository->localCheckoutPath();

        $problem = match (true) {
            ! $settings->allowsCodeChanges() => 'Letting Claude change code is turned off in Settings → PR review.',
            ! $settings->isClaudeConfigured() => 'Connect Claude in Settings → Claude first.',
            $checkout === null => "Link a local checkout of {$pullRequest->repository->full_name} in Settings → GitHub first.",
            $pullRequest->codeChanges()->whereIn('status', [CodeChangeStatus::Queued, CodeChangeStatus::Running, CodeChangeStatus::Pushing])->exists() => 'Claude is already working on this pull request.',
            default => null,
        };

        if ($problem !== null) {
            return back()->with('error', $problem);
        }

        $validated = $request->validate([
            'target' => ['required', Rule::enum(CodeChangeTarget::class)],
            'instructions' => ['nullable', 'string', 'max:5000', Rule::requiredIf(fn (): bool => blank($request->input('finding_ids')) && blank($request->input('comments')))],
            'finding_ids' => ['nullable', 'array'],
            'finding_ids.*' => ['integer', Rule::exists('review_findings', 'id')->where('pull_request_id', $pullRequest->id)],
            'comments' => ['nullable', 'array', 'max:50'],
            'comments.*.author' => ['required', 'string', 'max:255'],
            'comments.*.body' => ['required', 'string', 'max:20000'],
            'comments.*.path' => ['nullable', 'string', 'max:1024'],
            'comments.*.line' => ['nullable', 'integer'],
        ]);

        // A pull request from a fork never gets its code pushed to a branch of this repository.
        if (($refusal = $pullRequest->codeChangeRefusal(CodeChangeTarget::from($validated['target']))) !== null) {
            throw ValidationException::withMessages(['target' => $refusal]);
        }

        $codeChange = $pullRequest->codeChanges()->create([
            ...$validated,
            'status' => CodeChangeStatus::Queued,
            'checkout_path' => $checkout,
            'model' => $settings->claudeModel(),
        ]);

        MakeCodeChanges::dispatch($codeChange);

        return back()->with('success', 'Claude is working on the changes. You can review the diff before anything is pushed.');
    }

    public function push(CodeChange $codeChange, AppSettings $settings): RedirectResponse
    {
        if (! $settings->allowsPushing()) {
            return back()->with('error', 'Pushing is turned off in Settings → PR review.');
        }

        if ($codeChange->status !== CodeChangeStatus::Ready) {
            return back()->with('error', 'Only changes that are ready can be pushed.');
        }

        if (($refusal = $codeChange->pushRefusal()) !== null) {
            return back()->with('error', $refusal);
        }

        $codeChange->update(['status' => CodeChangeStatus::Pushing, 'error' => null]);
        PushCodeChange::dispatch($codeChange);

        return back()->with('success', $codeChange->target === CodeChangeTarget::NewPullRequest
            ? 'Pushing a new branch and opening a pull request…'
            : "Pushing to {$codeChange->destinationBranch()}…");
    }

    /**
     * Stop Claude before it finishes. The worker stops it within a second or two and removes the worktree.
     */
    public function cancel(CodeChange $codeChange): RedirectResponse
    {
        if (! $codeChange->status->isCancellable()) {
            return back();
        }

        $codeChange->update(['status' => CodeChangeStatus::Cancelled]);

        return back()->with('success', 'Claude was stopped. Nothing was changed.');
    }

    public function destroy(CodeChange $codeChange): RedirectResponse
    {
        if ($codeChange->status->isActive()) {
            return back()->with('error', 'Wait for Claude to finish before discarding these changes.');
        }

        $codeChange->update(['status' => CodeChangeStatus::Discarded]);

        // git runs in a queued job, never during a request: the app's server handles one request at a time.
        if ($codeChange->worktree_path !== null) {
            RemoveCodeChangeWorktree::dispatch($codeChange);
        }

        return back()->with('success', 'Changes discarded.');
    }
}
