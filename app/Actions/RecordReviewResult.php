<?php

namespace App\Actions;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stores Claude's answer for a review run without duplicating findings from earlier runs.
 *
 * A finding Claude reports again keeps the user's decision, and previous findings Claude
 * says are gone are marked resolved. New findings mark the pull request in lists until the user opens it.
 *
 * The run counts the findings that are new, still present and resolved. Ones the user dismissed aren't counted as still
 * present, the way they aren't counted as open anywhere else.
 *
 * @phpstan-type ReportedFinding array{problem: string, category: FindingCategory, severity: FindingSeverity, path: ?string, line: ?int, title: string, body: string, suggestion: ?string}
 * @phpstan-type PreviousFinding array{still_present: bool, line: ?int}
 */
class RecordReviewResult
{
    /**
     * @param  array{summary?: string, verdict?: string, findings?: list<array<string, mixed>>, previous_findings?: list<array<string, mixed>>}  $output
     */
    public function handle(ReviewRun $run, array $output): void
    {
        DB::transaction(function () use ($run, $output): void {
            $pullRequest = $run->pullRequest;
            $stored = $pullRequest->findings()->orderBy('id')->get()->keyBy('id');
            $reported = $this->reportedFindings($output['findings'] ?? []);
            $previous = $this->previousFindings($output['previous_findings'] ?? []);
            $repeated = $this->repeatedFindings($reported, $stored, $previous);
            $fingerprints = $stored->pluck('fingerprint')->all();
            $newCount = 0;
            $resolvedCount = 0;

            foreach ($reported as $index => $item) {
                $details = [
                    'severity' => $item['severity'],
                    'body' => $item['body'],
                    'suggestion' => $item['suggestion'],
                ];

                if (isset($repeated[$index])) {
                    $this->markStillPresent($repeated[$index], $run, $item['line'], $details);

                    continue;
                }

                $occurrence = 1;

                do {
                    $fingerprint = ReviewFinding::fingerprintFor($item['path'], $item['category'], $item['title'], $occurrence++);
                } while (in_array($fingerprint, $fingerprints, true));

                $fingerprints[] = $fingerprint;
                $newCount++;
                $pullRequest->findings()->create([
                    ...$details,
                    'review_run_id' => $run->id,
                    'last_seen_review_run_id' => $run->id,
                    'fingerprint' => $fingerprint,
                    'category' => $item['category'],
                    'path' => $item['path'],
                    'line' => $item['line'],
                    'title' => $item['title'],
                    'status' => FindingStatus::New,
                ]);
            }

            $stillPresent = $stored->only(array_map(fn (ReviewFinding $finding): int => $finding->id, $repeated));

            foreach ($stored->except($stillPresent->modelKeys())->only(array_keys($previous)) as $finding) {
                if ($previous[$finding->id]['still_present']) {
                    $this->markStillPresent($finding, $run, $previous[$finding->id]['line']);
                    $stillPresent->push($finding);
                } elseif ($finding->resolved_at === null) {
                    $finding->update(['resolved_at' => now()]);
                    $resolvedCount++;
                }
            }

            if ($newCount > 0) {
                $pullRequest->markFindingsUnseen();
            }

            $run->update([
                'summary' => $output['summary'] ?? null,
                'verdict' => $output['verdict'] ?? null,
                'new_findings_count' => $newCount,
                'repeated_findings_count' => $stillPresent->reject(fn (ReviewFinding $finding): bool => $finding->status->isDismissed())->count(),
                'resolved_findings_count' => $resolvedCount,
            ]);
        });
    }

    /**
     * What Claude lists in `findings`, each once. The same thing on another line is a finding of its own; on the same
     * line, Claude is repeating itself.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<ReportedFinding>
     */
    private function reportedFindings(array $items): array
    {
        $reported = [];

        foreach ($items as $item) {
            $category = FindingCategory::tryFrom((string) ($item['category'] ?? '')) ?? FindingCategory::Other;
            $title = trim((string) ($item['title'] ?? ''));
            $path = filled($item['path'] ?? null) ? preg_replace('#^(\./|/)+#', '', (string) $item['path']) : null;
            $line = $this->lineNumber($item['line'] ?? null);
            $body = (string) ($item['body'] ?? '');

            if ($title === '') {
                continue;
            }

            $problem = ReviewFinding::fingerprintFor($path, $category, $title);

            $reported[$problem.'|'.($line ?? $body)] ??= [
                'problem' => $problem,
                'category' => $category,
                'severity' => FindingSeverity::tryFrom((string) ($item['severity'] ?? '')) ?? FindingSeverity::Medium,
                'path' => $path,
                'line' => $line,
                'title' => $title,
                'body' => $body,
                'suggestion' => filled($item['suggestion'] ?? null) ? (string) $item['suggestion'] : null,
            ];
        }

        return array_values($reported);
    }

    /**
     * What Claude says about each earlier finding, by its id: whether it's still there, and on which line now.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<int, PreviousFinding>
     */
    private function previousFindings(array $items): array
    {
        $previous = [];

        foreach ($items as $item) {
            if (is_int($item['id'] ?? null)) {
                $previous[$item['id']] = [
                    'still_present' => (bool) ($item['still_present'] ?? true),
                    'line' => $this->lineNumber($item['line'] ?? null),
                ];
            }
        }

        return $previous;
    }

    private function lineNumber(mixed $line): ?int
    {
        return is_numeric($line) && (int) $line > 0 ? (int) $line : null;
    }

    /**
     * The earlier finding that each reported one repeats, by the position of the reported one. Claude is told not to
     * repeat them, so one with the title of an earlier finding is usually the same mistake in another place: a finding
     * of its own. It is the earlier one when it is on the same line, or when Claude left open where that one is now.
     *
     * @param  list<ReportedFinding>  $reported
     * @param  Collection<int, ReviewFinding>  $stored
     * @param  array<int, PreviousFinding>  $previous
     * @return array<int, ReviewFinding>
     */
    private function repeatedFindings(array $reported, Collection $stored, array $previous): array
    {
        // Worked out again rather than read from the row, because earlier versions made fingerprints differently.
        $byProblem = $stored->groupBy(fn (ReviewFinding $finding): string => ReviewFinding::fingerprintFor($finding->path, $finding->category, $finding->title));
        $repeated = [];

        // Pair the ones on the same line first, so none of those is taken by one that only has the same title.
        foreach ([$this->isOnSameLine(...), $this->isSomewhereUnknown(...)] as $isTheSame) {
            foreach ($reported as $index => $item) {
                $repeated[$index] ??= $byProblem->get($item['problem'])?->first(
                    fn (ReviewFinding $finding): bool => ! in_array($finding, $repeated, true) && $isTheSame($finding, $item['line'], $previous[$finding->id] ?? null),
                );
            }
        }

        return array_filter($repeated);
    }

    /**
     * Whether a reported finding is on the line of an earlier one, before or after new commits moved it. Two about a
     * whole file are the same, unless Claude says the earlier one is fixed.
     *
     * @param  PreviousFinding|null  $answer
     */
    private function isOnSameLine(ReviewFinding $finding, ?int $line, ?array $answer): bool
    {
        if ($line === null) {
            return $finding->line === null && ($answer['still_present'] ?? true);
        }

        return in_array($line, [$finding->line, $answer['line'] ?? null], true);
    }

    /**
     * Whether an earlier finding that is still open can be anywhere: Claude didn't answer for it, or not with a line.
     *
     * @param  PreviousFinding|null  $answer
     */
    private function isSomewhereUnknown(ReviewFinding $finding, ?int $line, ?array $answer): bool
    {
        return $finding->resolved_at === null
            && ($answer === null || ($answer['still_present'] && $answer['line'] === null && $finding->line !== null));
    }

    /**
     * An earlier finding is still there. Its line is numbered in the commit of the review it was last seen in, so the
     * two only change together.
     *
     * @param  array<string, mixed>  $details
     */
    private function markStillPresent(ReviewFinding $finding, ReviewRun $run, ?int $line, array $details = []): void
    {
        $finding->update([
            ...$details,
            'resolved_at' => null,
            ...($line !== null || $finding->line === null ? ['line' => $line, 'last_seen_review_run_id' => $run->id] : []),
        ]);
    }
}
