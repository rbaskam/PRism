<?php

namespace App\Jobs;

use App\Enums\AlertType;
use App\Enums\CodeChangeStatus;
use App\Models\CodeChange;
use App\Models\GithubAccount;
use App\Models\ReviewFinding;
use App\Services\Alerts;
use App\Services\Claude\ClaudeCode;
use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeStoppedException;
use App\Services\Git\Git;
use App\Services\Git\PullRequestCheckout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lets Claude change a pull request's code in a worktree and commit the result locally.
 * Nothing is pushed until the user has looked at the diff and approved it. Stops Claude as soon as the user cancels.
 */
class MakeCodeChanges implements ShouldQueue
{
    use Queueable;

    /**
     * Diffs larger than this are cut short in the database, and the change can't be pushed: the user hasn't seen all
     * of it. The full change is still in the worktree.
     */
    public const MAX_STORED_DIFF_BYTES = 1_000_000;

    /**
     * Claude may change code for up to 28 minutes, if the job has that long left.
     */
    public const CLAUDE_TIMEOUT = 1700;

    /**
     * Kept back after Claude for committing what it left, reading the commits and the diff (8 git commands), removing
     * the worktree when nothing changed, and saving the result.
     */
    public const FINISHING_SECONDS = 8 * Git::COMMAND_TIMEOUT + Git::REMOVE_WORKTREE_TIMEOUT + 60;

    public int $tries = 1;

    /**
     * Preparing the worktree, Claude's work and finishing up all fit in this: Claude gets what's left.
     */
    public int $timeout = 1800;

    public function __construct(public CodeChange $codeChange)
    {
        $this->onQueue(RunPullRequestReview::QUEUE);
    }

    public function handle(ClaudeCode $claude, Git $git, Alerts $alerts): void
    {
        $change = $this->codeChange;

        // Cancelled while it waited for the worker.
        if ($change->status !== CodeChangeStatus::Queued) {
            return;
        }

        $pullRequest = $change->pullRequest->load('repository');
        $repository = $pullRequest->repository->full_name;
        $account = GithubAccount::current() ?? throw new \RuntimeException('Connect GitHub before asking Claude to change code.');

        $deadline = now()->addSeconds($this->timeout - self::FINISHING_SECONDS);
        $change->update(['status' => CodeChangeStatus::Running, 'started_at' => now(), 'error' => null]);

        $branch = "prism/change-{$change->id}";
        $worktree = $git->worktreePath($repository, "pr-{$pullRequest->number}-change-{$change->id}");

        // One job at a time fetches and adds worktrees in a checkout, as other review runners may be working in it.
        $base = PullRequestCheckout::lock($change->checkout_path)->block(
            PullRequestCheckout::WAIT_FOR_CHECKOUT_SECONDS,
            function () use ($git, $change, $repository, $pullRequest, $account, $worktree, $branch): string {
                // Only change the commit the user saw: refuse when the pull request has moved on since PRism synced it.
                $base = $git->fetchPullRequestHead($change->checkout_path, $repository, $pullRequest->number, $account->token, $pullRequest->head_sha);
                $git->addWorktree($change->checkout_path, $worktree, $base, $branch);

                return $base;
            },
        );
        $change->update(['worktree_path' => $worktree, 'branch' => $branch, 'base_sha' => $base]);

        try {
            $result = $claude->run(
                prompt: $this->prompt($repository),
                jsonSchema: [
                    'type' => 'object',
                    'properties' => [
                        'summary' => ['type' => 'string', 'description' => 'What you changed and why, in GitHub markdown.'],
                        'commit_message' => ['type' => 'string', 'description' => 'A conventional commit message for any changes left uncommitted.'],
                    ],
                    'required' => ['summary', 'commit_message'],
                ],
                systemPrompt: 'You are changing code in a git worktree of a pull request for the developer who owns it. Edit files and make local commits only. Never push, never change git remotes or configuration, and never touch files outside the working directory.',
                workingDirectory: $worktree,
                githubToken: $account->token,
                allowedTools: ClaudeCode::EDITING_COMMANDS,
                timeoutSeconds: ClaudeCode::timeoutBefore($deadline, self::CLAUDE_TIMEOUT),
                tools: ClaudeCode::EDITING_TOOLS,
                keepRunning: fn (): bool => ! $this->isStopped(),
                repository: $repository,
            );
        } catch (ClaudeStoppedException) {
            $git->removeWorktree($change->checkout_path, $worktree, $branch);

            return;
        }

        // Whatever happens to its work, this is what it cost.
        $change->update(['cost_usd' => $result->costUsd, 'duration_ms' => $result->durationMs]);

        if ($git->hasUncommittedChanges($worktree)) {
            $git->commitAll(
                $worktree,
                Str::limit((string) ($result->structuredOutput['commit_message'] ?? 'Apply review fixes'), 500, ''),
                $account->name ?? $account->login,
                "{$account->github_id}+{$account->login}@users.noreply.github.com",
            );
        }

        // Everything below describes this exact commit, which is the one pushed if the user approves it.
        $head = $git->head($worktree);
        $commits = $git->commitsSince($worktree, $base, $head);

        if ($commits === []) {
            $git->removeWorktree($change->checkout_path, $worktree, $branch);
        }

        $diff = $commits === [] ? ['diff' => '', 'files_changed' => 0, 'additions' => 0, 'deletions' => 0] : $git->diffSince($worktree, $base, $head);
        $storedDiff = Str::limit($diff['diff'], self::MAX_STORED_DIFF_BYTES, "\n… diff truncated …");

        // Stopped just as Claude finished.
        if ($this->isStopped()) {
            if ($commits !== []) {
                $git->removeWorktree($change->checkout_path, $worktree, $branch);
            }

            return;
        }

        $change->update([
            'status' => $commits === [] ? CodeChangeStatus::NoChanges : CodeChangeStatus::Ready,
            'head_sha' => $commits === [] ? null : $head,
            'summary' => $result->structuredOutput['summary'] ?? $result->text,
            'commits' => $commits,
            'diff' => $storedDiff,
            'diff_truncated' => $storedDiff !== $diff['diff'],
            'files_changed' => $diff['files_changed'],
            'additions' => $diff['additions'],
            'deletions' => $diff['deletions'],
        ]);

        $alerts->raise(
            AlertType::ReviewFinished,
            $commits === [] ? 'Claude made no changes' : "Claude's changes are ready to review",
            $pullRequest->reference(),
            Alerts::pullRequestUrl($pullRequest, 'changes'),
            $pullRequest,
        );
    }

    public function failed(?Throwable $exception): void
    {
        $change = $this->codeChange->fresh();
        $wasStopped = in_array($change?->status, [CodeChangeStatus::Cancelled, CodeChangeStatus::Discarded], true);

        // Finished before the queue gave up on the job: the changes, and the worktree they're pushed from, stay.
        if ($change === null || ! ($wasStopped || $change->status->isCancellable())) {
            return;
        }

        if ($change->worktree_path !== null) {
            rescue(fn () => app(Git::class)->removeWorktree($change->checkout_path, $change->worktree_path, $change->branch), report: false);
        }

        // The user already stopped it, so there is no failure to report.
        if ($wasStopped) {
            return;
        }

        $change->update([
            'status' => CodeChangeStatus::Failed,
            'error' => ClaudeException::describe($exception),
            ...ClaudeException::usage($exception),
        ]);

        app(Alerts::class)->raise(
            AlertType::ReviewFinished,
            "Claude couldn't make the changes",
            $change->pullRequest->reference(),
            Alerts::pullRequestUrl($change->pullRequest, 'changes'),
            $change->pullRequest,
        );
    }

    /**
     * Whether the user stopped Claude. They may have removed the stopped change as well by the time this is asked.
     */
    private function isStopped(): bool
    {
        return CodeChange::query()->whereKey($this->codeChange->id)->value('status') !== CodeChangeStatus::Running;
    }

    private function prompt(string $repository): string
    {
        $change = $this->codeChange;
        $pullRequest = $change->pullRequest;
        $lines = [
            "You are working on pull request {$repository}#{$pullRequest->number} \"{$pullRequest->title}\" ({$pullRequest->head_ref} into {$pullRequest->base_ref}).",
            'The working directory is a git worktree at the head of the pull request.',
            "Read it with `gh pr view {$pullRequest->number}` and `gh pr diff {$pullRequest->number}` if you need more context (gh is already set up for {$repository}, so don't pass --repo).",
        ];

        if (filled($change->instructions)) {
            $lines[] = "\nWhat the developer wants:\n{$change->instructions}";
        }

        $findings = ReviewFinding::query()->whereKey($change->finding_ids ?? [])->where('pull_request_id', $pullRequest->id)->get();

        if ($findings->isNotEmpty()) {
            $lines[] = "\nFix these review findings:";

            foreach ($findings as $finding) {
                $location = $finding->path ? " ({$finding->path}".($finding->line ? ":{$finding->line}" : '').')' : '';
                $lines[] = "- {$finding->title}{$location}: {$finding->body}".($finding->suggestion ? " Suggested fix: {$finding->suggestion}" : '');
            }
        }

        if (filled($change->comments)) {
            $lines[] = "\nAddress these review comments:";

            foreach ($change->comments as $comment) {
                $location = isset($comment['path']) ? " on {$comment['path']}".(isset($comment['line']) ? ":{$comment['line']}" : '') : '';
                $lines[] = "- @{$comment['author']}{$location}: {$comment['body']}";
            }
        }

        $lines[] = "\nMake focused, minimal changes that match the code style around them, then commit them with clear conventional commit messages (for example `fix: handle missing customer`). Do not push. Summarise what you changed.";

        return implode("\n", $lines);
    }
}
