<?php

namespace App\Services;

use App\Enums\AiTaskStatus;
use App\Enums\CodeChangeStatus;
use App\Enums\FindingStatus;
use App\Models\CodeChange;
use App\Models\CodeQuestion;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What Claude's work has cost and how it went, from what each review, question and code change recorded: how long
 * reviews take, what they cost, and how many of their findings the user marked as not useful.
 *
 * @phpstan-type Work array{kind: string, pull_request_id: int, is_completed: bool, cost_usd: float|null, duration_ms: int|null, at: string|null, is_ultracode: bool}
 * @phpstan-type FinishedWork array{at: string, kind: string, cost_usd: float, duration_ms: int}
 * @phpstan-type RepositoryUsage array{id: int, full_name: string, has_custom_review_prompt: bool, reviews: int, duration_ms: int, cost_usd: float, typical_review_duration_ms: int|null, findings: int, not_useful_findings: int}
 * @phpstan-type Totals array{reviews: int, questions: int, code_changes: int, duration_ms: int, cost_usd: float, cost_by_kind: array<string, float>, typical_review_duration_ms: int|null, findings: int, not_useful_findings: int}
 */
class ClaudeUsage
{
    /**
     * The periods the Stats page offers, in days.
     */
    public const PERIODS = [7, 30, 90];

    public const DEFAULT_PERIOD = 30;

    /**
     * How many of the latest completed reviews the typical duration is worked out from.
     */
    public const TYPICAL_FROM_LATEST = 20;

    /**
     * Fewer completed reviews than this say too little about how long the next one takes.
     */
    public const TYPICAL_NEEDS_AT_LEAST = 3;

    /**
     * How long a review of this repository's pull requests usually takes: the median of its latest completed reviews,
     * or of every repository's while it has had too few to go by. Null until there are enough reviews at all. Ultracode
     * reviews take several times as long, so they don't count.
     *
     * @return array{duration_ms: int, scope: 'repository'|'all'}|null
     */
    public function typicalReviewDuration(Repository $repository): ?array
    {
        $ofRepository = $this->latestReviewDurations($repository);

        if ($ofRepository->count() >= self::TYPICAL_NEEDS_AT_LEAST) {
            return ['duration_ms' => (int) self::median($ofRepository), 'scope' => 'repository'];
        }

        $ofAll = $this->latestReviewDurations();

        return $ofAll->count() >= self::TYPICAL_NEEDS_AT_LEAST
            ? ['duration_ms' => (int) self::median($ofAll), 'scope' => 'all']
            : null;
    }

    /**
     * Everything Claude did in the last $days days: totals, each piece of work that took time or reported a cost
     * (oldest first, for the page to add up per day in the user's own time zone) and a row per repository, most
     * expensive first.
     *
     * @return array{totals: Totals, work: list<FinishedWork>, repositories: list<RepositoryUsage>}
     */
    public function summary(int $days): array
    {
        $since = now()->subDays($days);

        $work = $this->reviews($since)->concat($this->questions($since))->concat($this->codeChanges($since));
        $findings = ReviewFinding::query()->where('created_at', '>=', $since)->get(['id', 'pull_request_id', 'status']);
        $completed = $work->where('is_completed', true);
        $completedReviews = $completed->where('kind', ClaudeActivity::REVIEW);

        return [
            'totals' => [
                'reviews' => $completedReviews->count(),
                'questions' => $completed->where('kind', ClaudeActivity::QUESTION)->count(),
                'code_changes' => $completed->where('kind', ClaudeActivity::CHANGE)->count(),
                'duration_ms' => (int) $work->sum('duration_ms'),
                'cost_usd' => self::cost($work),
                'cost_by_kind' => collect([ClaudeActivity::REVIEW, ClaudeActivity::QUESTION, ClaudeActivity::CHANGE])
                    ->mapWithKeys(fn (string $kind): array => [$kind => self::cost($work->where('kind', $kind))])
                    ->all(),
                'typical_review_duration_ms' => self::typicalDuration($completedReviews),
                'findings' => $findings->count(),
                'not_useful_findings' => $findings->where('status', FindingStatus::NotUseful)->count(),
            ],
            'work' => $work
                ->filter(fn (array $item): bool => $item['at'] !== null && ($item['cost_usd'] !== null || $item['duration_ms'] !== null))
                ->map(fn (array $item): array => [
                    'at' => (string) $item['at'],
                    'kind' => $item['kind'],
                    'cost_usd' => (float) $item['cost_usd'],
                    'duration_ms' => (int) $item['duration_ms'],
                ])
                ->sortBy('at')
                ->values()
                ->all(),
            'repositories' => $this->repositories($work, $findings),
        ];
    }

    /**
     * @return Collection<int, Work>
     */
    private function reviews(Carbon $since): Collection
    {
        return ReviewRun::query()
            ->where('created_at', '>=', $since)
            ->get(['id', 'pull_request_id', 'status', 'ultracode', 'cost_usd', 'duration_ms', 'created_at'])
            ->toBase()
            ->map(fn (ReviewRun $run): array => self::work(
                ClaudeActivity::REVIEW, $run->pull_request_id, $run->status === AiTaskStatus::Completed, $run->cost_usd, $run->duration_ms, $run->created_at, $run->ultracode,
            ));
    }

    /**
     * @return Collection<int, Work>
     */
    private function questions(Carbon $since): Collection
    {
        return CodeQuestion::query()
            ->where('created_at', '>=', $since)
            ->get(['id', 'pull_request_id', 'status', 'cost_usd', 'duration_ms', 'created_at'])
            ->toBase()
            ->map(fn (CodeQuestion $question): array => self::work(
                ClaudeActivity::QUESTION, $question->pull_request_id, $question->status === AiTaskStatus::Completed, $question->cost_usd, $question->duration_ms, $question->created_at,
            ));
    }

    /**
     * A code change counts once Claude has finished making it, whether the user then pushed or discarded it.
     *
     * @return Collection<int, Work>
     */
    private function codeChanges(Carbon $since): Collection
    {
        return CodeChange::query()
            ->where('created_at', '>=', $since)
            ->get(['id', 'pull_request_id', 'status', 'cost_usd', 'duration_ms', 'created_at'])
            ->toBase()
            ->map(fn (CodeChange $change): array => self::work(
                ClaudeActivity::CHANGE,
                $change->pull_request_id,
                ! in_array($change->status, [CodeChangeStatus::Queued, CodeChangeStatus::Running, CodeChangeStatus::Failed, CodeChangeStatus::Cancelled], true),
                $change->cost_usd,
                $change->duration_ms,
                $change->created_at,
            ));
    }

    /**
     * @return Work
     */
    private static function work(string $kind, int $pullRequestId, bool $isCompleted, ?float $costUsd, ?int $durationMs, ?Carbon $at, bool $isUltracode = false): array
    {
        return [
            'kind' => $kind,
            'pull_request_id' => $pullRequestId,
            'is_completed' => $isCompleted,
            'cost_usd' => $costUsd,
            'duration_ms' => $durationMs,
            'at' => $at?->toIso8601String(),
            'is_ultracode' => $isUltracode,
        ];
    }

    /**
     * @param  Collection<int, Work>  $work
     * @param  EloquentCollection<int, ReviewFinding>  $findings
     * @return list<RepositoryUsage>
     */
    private function repositories(Collection $work, EloquentCollection $findings): array
    {
        $repositoryOf = PullRequest::query()
            ->whereIn('id', $work->pluck('pull_request_id')->merge($findings->pluck('pull_request_id'))->unique())
            ->pluck('repository_id', 'id');

        return Repository::query()
            ->whereIn('id', $repositoryOf->unique())
            ->get()
            ->toBase()
            ->map(function (Repository $repository) use ($work, $findings, $repositoryOf): array {
                $repositoryWork = $work->filter(fn (array $item): bool => $repositoryOf->get($item['pull_request_id']) === $repository->id);
                $completedReviews = $repositoryWork->where('kind', ClaudeActivity::REVIEW)->where('is_completed', true);
                $repositoryFindings = $findings->filter(fn (ReviewFinding $finding): bool => $repositoryOf->get($finding->pull_request_id) === $repository->id);

                return [
                    'id' => $repository->id,
                    'full_name' => $repository->full_name,
                    'has_custom_review_prompt' => $repository->hasCustomReviewPrompt(),
                    'reviews' => $completedReviews->count(),
                    'duration_ms' => (int) $repositoryWork->sum('duration_ms'),
                    'cost_usd' => self::cost($repositoryWork),
                    'typical_review_duration_ms' => self::typicalDuration($completedReviews),
                    'findings' => $repositoryFindings->count(),
                    'not_useful_findings' => $repositoryFindings->where('status', FindingStatus::NotUseful)->count(),
                ];
            })
            ->sortBy([['cost_usd', 'desc'], ['full_name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * The durations of the latest completed reviews, of one repository's pull requests or of all of them.
     *
     * @return Collection<int, int>
     */
    private function latestReviewDurations(?Repository $repository = null): Collection
    {
        return ReviewRun::query()
            ->where('status', AiTaskStatus::Completed)
            ->where('ultracode', false)
            ->whereNotNull('duration_ms')
            ->when($repository, fn ($query) => $query->whereRelation('pullRequest', 'repository_id', $repository->id))
            ->latest('id')
            ->limit(self::TYPICAL_FROM_LATEST)
            ->pluck('duration_ms');
    }

    /**
     * Rounded to the cent, so adding up many small costs doesn't leave a long tail of decimals.
     *
     * @param  Collection<int, Work>  $work
     */
    private static function cost(Collection $work): float
    {
        return round((float) $work->sum('cost_usd'), 2);
    }

    /**
     * How long a review usually takes. Like typicalReviewDuration() it leaves out ultracode reviews, unless there are no
     * others.
     *
     * @param  Collection<int, Work>  $completedReviews
     */
    private static function typicalDuration(Collection $completedReviews): ?int
    {
        $ordinary = $completedReviews->where('is_ultracode', false)->pluck('duration_ms')->filter();

        return self::median($ordinary->isNotEmpty() ? $ordinary : $completedReviews->pluck('duration_ms')->filter());
    }

    /**
     * The middle value, which one unusually long review doesn't drag up the way it does an average.
     *
     * @param  Collection<int, int>  $values
     */
    private static function median(Collection $values): ?int
    {
        return $values->isEmpty() ? null : (int) round((float) $values->median());
    }
}
