<?php

namespace App\Jobs;

use App\Actions\RecordReviewResult;
use App\Actions\RefreshPullRequest;
use App\Enums\AiTaskStatus;
use App\Enums\AlertType;
use App\Models\GithubAccount;
use App\Models\ReviewRun;
use App\Services\Alerts;
use App\Services\Claude\ClaudeCode;
use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeResult;
use App\Services\Claude\ClaudeStoppedException;
use App\Services\Claude\PullRequestReviewPrompt;
use App\Services\Git\Git;
use App\Services\Git\PullRequestCheckout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks Claude Code to review a pull request and records what it found. Stops Claude as soon as the user cancels.
 */
class RunPullRequestReview implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'reviews';

    /**
     * Claude may review for up to 25 minutes.
     */
    public const CLAUDE_TIMEOUT = 1500;

    /**
     * An ultracode review has agents working one after another as well as side by side, so it may take 55 minutes.
     */
    public const ULTRACODE_TIMEOUT = 3300;

    /**
     * What an ultracode review gets instead of $timeout.
     */
    public const ULTRACODE_JOB_TIMEOUT = 3600;

    /**
     * Kept back at the end of the job for saving the findings.
     */
    public const SAVING_SECONDS = 60;

    public int $tries = 1;

    /**
     * Preparing the worktree, Claude's review and removing the worktree all fit in this: Claude gets what's left.
     */
    public int $timeout = 1800;

    public function __construct(public ReviewRun $reviewRun)
    {
        $this->onQueue(self::QUEUE);

        if ($reviewRun->ultracode) {
            $this->timeout = self::ULTRACODE_JOB_TIMEOUT;
        }
    }

    public function handle(
        ClaudeCode $claude,
        PullRequestCheckout $checkout,
        PullRequestReviewPrompt $prompt,
        RecordReviewResult $recordResult,
        Alerts $alerts,
        RefreshPullRequest $refresh,
    ): void {
        $run = $this->reviewRun;

        // Cancelled while it waited for the worker.
        if ($run->status !== AiTaskStatus::Queued) {
            return;
        }

        $pullRequest = $run->pullRequest->load('repository');
        $account = GithubAccount::current();
        $claudeTimeout = $run->ultracode ? self::ULTRACODE_TIMEOUT : self::CLAUDE_TIMEOUT;

        $deadline = now()->addSeconds($this->timeout - self::SAVING_SECONDS);
        $run->update(['status' => AiTaskStatus::Running, 'started_at' => now(), 'error' => null]);

        // Claude reads the diff from GitHub, which can have commits PRism hasn't synced yet. Without a connection the
        // review goes on with what is known: Claude may still have the code in the local checkout.
        if ($account !== null) {
            rescue(fn (): array => $refresh->handle($pullRequest, $account));
        }

        $run->update(['head_sha' => $pullRequest->head_sha ?? $run->head_sha]);

        try {
            $result = $checkout->using($pullRequest, function (?string $worktree) use ($claude, $prompt, $run, $pullRequest, $account, $deadline, $claudeTimeout): ClaudeResult {
                // Worth saying: the user linked a checkout and expects Claude to have read more than the diff.
                if ($worktree === null && $pullRequest->repository->localCheckoutPath() !== null) {
                    $run->update(['checkout_failed' => true]);
                }

                $timeoutSeconds = ClaudeCode::timeoutBefore(
                    $worktree === null ? $deadline : $deadline->copy()->subSeconds(Git::REMOVE_WORKTREE_TIMEOUT),
                    $claudeTimeout,
                );

                return $claude->run(
                    prompt: $run->prompt,
                    jsonSchema: PullRequestReviewPrompt::schema(),
                    systemPrompt: $prompt->systemPrompt(
                        $pullRequest,
                        $pullRequest->findings()->whereNull('resolved_at')->get(),
                        $worktree !== null,
                        $run->ultracode ? intdiv($timeoutSeconds, 60) : null,
                    ),
                    workingDirectory: $worktree,
                    githubToken: $account?->token,
                    timeoutSeconds: $timeoutSeconds,
                    keepRunning: fn (): bool => $this->keepRunning($run),
                    repository: $pullRequest->repository->full_name,
                    effort: $run->effort,
                    ultracode: $run->ultracode,
                );
            }, $run->head_sha);
        } catch (ClaudeStoppedException) {
            return;
        }

        // Whatever happens to its answer, this is what it cost.
        $run->update([
            'raw_output' => $result->rawOutput,
            'cost_usd' => $result->costUsd,
            'duration_ms' => $result->durationMs,
            'session_id' => $result->sessionId,
        ]);

        // Cancelled just as Claude finished.
        if ($this->isCancelled($run)) {
            return;
        }

        if ($result->structuredOutput === null) {
            throw new ClaudeException('Claude finished without returning review findings. '.Str::limit($result->text, 300));
        }

        $recordResult->handle($run, $result->structuredOutput);

        $run->update(['status' => AiTaskStatus::Completed, 'finished_at' => now()]);

        $alerts->raise(
            AlertType::ReviewFinished,
            'AI review finished',
            "{$pullRequest->reference()}: ".trans_choice('{0} no new findings|{1} 1 new finding|[2,*] :count new findings', $run->new_findings_count),
            Alerts::pullRequestUrl($pullRequest, 'findings'),
            $pullRequest,
        );
    }

    public function failed(?Throwable $exception): void
    {
        // Cancelled, or already marked as interrupted, before the queue gave up on it.
        if ($this->reviewRun->fresh()?->status->isActive() !== true) {
            return;
        }

        $this->reviewRun->update([
            'status' => AiTaskStatus::Failed,
            'error' => ClaudeException::describe($exception),
            'finished_at' => now(),
            ...ClaudeException::usage($exception),
        ]);

        $pullRequest = $this->reviewRun->pullRequest;

        app(Alerts::class)->raise(AlertType::ReviewFinished, 'AI review failed', $pullRequest->reference(), Alerts::pullRequestUrl($pullRequest, 'history'), $pullRequest);
    }

    /**
     * Whether Claude should carry on: not once the user has cancelled the review. Touches the run every so often so
     * it can be told apart from one PRism quit in the middle of (see ReviewRun::scopeInterrupted()).
     */
    private function keepRunning(ReviewRun $run): bool
    {
        if ($this->isCancelled($run)) {
            return false;
        }

        if ($run->updated_at === null || $run->updated_at->lte(now()->subSeconds(ReviewRun::HEARTBEAT_SECONDS))) {
            $run->touch();
            $this->holdJob();
        }

        return true;
    }

    /**
     * Keep the job while Claude works. The queue gives a job to another runner once it has been held for `retry_after`
     * (see config/queue.php), which an ultracode review can outlast, and that runner would mark the review as failed.
     */
    private function holdJob(): void
    {
        if (! $this->job instanceof DatabaseJob) {
            return;
        }

        $queue = config('queue.connections.'.$this->job->getConnectionName());

        rescue(fn (): int => DB::connection($queue['connection'] ?? null)
            ->table($queue['table'])
            ->where('id', $this->job->getJobId())
            ->update(['reserved_at' => now()->getTimestamp()]));
    }

    private function isCancelled(ReviewRun $run): bool
    {
        return ReviewRun::query()->whereKey($run->id)->value('status') === AiTaskStatus::Cancelled;
    }
}
