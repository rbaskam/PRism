<?php

namespace App\Services;

use App\Actions\QueuePullRequestReview;
use App\Enums\AiTaskStatus;
use App\Enums\CodeChangeStatus;
use App\Models\CodeChange;
use App\Models\CodeQuestion;
use App\Models\PullRequest;
use App\Models\ReplyDraft;
use App\Models\ReviewRun;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What Claude's review runners are doing right now: the reviews, questions, reply drafts and code changes they are
 * working on, and the ones waiting for a free runner in the order they will start. They all share the runners the
 * user chose under Settings → PR review (see ReviewRunners), so a review can wait behind a question or a fix.
 *
 * @phpstan-type Task array{id: string, kind: string, pull_request_id: int, reference: string, title: string, status: string, since: string|null}
 */
class ClaudeActivity
{
    public const REVIEW = 'review';

    public const QUESTION = 'question';

    public const REPLY = 'reply';

    public const CHANGE = 'change';

    /**
     * No question, reply draft or code change runs for longer: MakeCodeChanges has the longest time limit. An ultracode
     * review can, but a review shows that it's still going (see QueuePullRequestReview::whereActive()).
     */
    private const LONGEST_JOB_SECONDS = 1800;

    public function __construct(private readonly AppSettings $settings) {}

    /**
     * The runners the user chose, what each busy one is working on (longest running first) and what is waiting
     * (next to start first).
     *
     * @return array{runners: int, running: list<Task>, queued: list<Task>}
     */
    public function summary(): array
    {
        $tasks = collect([...$this->reviews(), ...$this->questions(), ...$this->replyDrafts(), ...$this->codeChanges()])
            ->sortBy([['since', 'asc'], ['id', 'asc']]);

        return [
            'runners' => $this->settings->reviewRunners(),
            'running' => $tasks->where('status', AiTaskStatus::Running->value)->values()->all(),
            'queued' => $tasks->where('status', AiTaskStatus::Queued->value)->values()->all(),
        ];
    }

    /**
     * @return Collection<int, Task>
     */
    private function reviews(): Collection
    {
        return ReviewRun::query()
            ->where(QueuePullRequestReview::whereActive(...))
            ->with('pullRequest.repository')
            ->get()
            ->map(fn (ReviewRun $run): array => $this->task(
                self::REVIEW,
                $run->id,
                $run->pullRequest,
                $run->status === AiTaskStatus::Running,
                $run->status === AiTaskStatus::Running ? ($run->started_at ?? $run->created_at) : $run->created_at,
            ));
    }

    /**
     * @return Collection<int, Task>
     */
    private function questions(): Collection
    {
        return CodeQuestion::query()
            ->where(fn (Builder $query) => $this->whereActive($query, AiTaskStatus::Queued, AiTaskStatus::Running, 'started_at'))
            ->with('pullRequest.repository')
            ->get()
            ->map(fn (CodeQuestion $question): array => $this->task(
                self::QUESTION,
                $question->id,
                $question->pullRequest,
                $question->status === AiTaskStatus::Running,
                $question->status === AiTaskStatus::Running ? ($question->started_at ?? $question->created_at) : $question->created_at,
            ));
    }

    /**
     * A reply draft doesn't record when Claude started on it, so the time it was last saved stands in: it becomes
     * "running" in that same save.
     *
     * @return Collection<int, Task>
     */
    private function replyDrafts(): Collection
    {
        return ReplyDraft::query()
            ->where(fn (Builder $query) => $this->whereActive($query, AiTaskStatus::Queued, AiTaskStatus::Running, 'updated_at'))
            ->with('pullRequest.repository')
            ->get()
            ->map(fn (ReplyDraft $draft): array => $this->task(
                self::REPLY,
                $draft->id,
                $draft->pullRequest,
                $draft->status === AiTaskStatus::Running,
                $draft->status === AiTaskStatus::Running ? $draft->updated_at : $draft->created_at,
            ));
    }

    /**
     * Pushing an approved change happens on the default queue, so only changes Claude is still making use a runner.
     *
     * @return Collection<int, Task>
     */
    private function codeChanges(): Collection
    {
        return CodeChange::query()
            ->where(fn (Builder $query) => $this->whereActive($query, CodeChangeStatus::Queued, CodeChangeStatus::Running, 'started_at'))
            ->with('pullRequest.repository')
            ->get()
            ->map(fn (CodeChange $change): array => $this->task(
                self::CHANGE,
                $change->id,
                $change->pullRequest,
                $change->status === CodeChangeStatus::Running,
                $change->status === CodeChangeStatus::Running ? ($change->started_at ?? $change->created_at) : $change->created_at,
            ));
    }

    /**
     * Limit a query to work that is waiting for a runner or being done. Work still marked as running after the
     * longest one can take was interrupted, usually because PRism quit, and work that has waited a day
     * was lost; neither is holding a runner.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function whereActive(Builder $query, BackedEnum $queued, BackedEnum $running, string $runningSince): void
    {
        $query
            ->where(fn (Builder $query) => $query
                ->where('status', $queued)
                ->where('created_at', '>=', now()->subHours(QueuePullRequestReview::QUEUED_FOR_AT_MOST_HOURS)))
            ->orWhere(fn (Builder $query) => $query
                ->where('status', $running)
                ->where($runningSince, '>=', now()->subSeconds(self::LONGEST_JOB_SECONDS)));
    }

    /**
     * @return Task
     */
    private function task(string $kind, int $id, PullRequest $pullRequest, bool $isRunning, ?Carbon $since): array
    {
        return [
            'id' => "{$kind}-{$id}",
            'kind' => $kind,
            'pull_request_id' => $pullRequest->id,
            'reference' => $pullRequest->reference(),
            'title' => $pullRequest->title,
            'status' => ($isRunning ? AiTaskStatus::Running : AiTaskStatus::Queued)->value,
            'since' => $since?->toIso8601String(),
        ];
    }
}
