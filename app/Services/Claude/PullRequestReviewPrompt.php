<?php

namespace App\Services\Claude;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewFinding;
use App\Services\AppSettings;
use Illuminate\Support\Collection;

/**
 * Builds what Claude is told when reviewing a pull request: the user's prompt template,
 * the app's ground rules, and the findings from earlier runs so nothing is reported twice.
 */
class PullRequestReviewPrompt
{
    public function __construct(private readonly AppSettings $settings) {}

    /**
     * The prompt template for a repository's reviews: its own prompt when it has one, otherwise the app-wide prompt.
     */
    public function template(Repository $repository): string
    {
        return $repository->hasCustomReviewPrompt() ? (string) $repository->review_prompt : $this->settings->reviewPrompt();
    }

    /**
     * Render the review prompt template for a pull request.
     */
    public function prompt(PullRequest $pullRequest): string
    {
        return strtr($this->template($pullRequest->repository), [
            '{number}' => (string) $pullRequest->number,
            '{repository}' => $pullRequest->repository->full_name,
            '{title}' => $pullRequest->title,
            '{author}' => (string) $pullRequest->author_login,
            '{head}' => (string) $pullRequest->head_ref,
            '{base}' => (string) $pullRequest->base_ref,
            '{url}' => $pullRequest->html_url,
        ]);
    }

    /**
     * Pass `$ultracodeMinutes` for a review by several agents: how long all of them together have.
     *
     * @param  Collection<int, ReviewFinding>  $previousFindings
     */
    public function systemPrompt(PullRequest $pullRequest, Collection $previousFindings, bool $hasLocalCheckout, ?int $ultracodeMinutes = null): string
    {
        $repository = $pullRequest->repository->full_name;
        $number = $pullRequest->number;

        $lines = [
            "You are reviewing GitHub pull request {$repository}#{$number} for a developer using a desktop review app.",
            '',
            'Ground rules:',
            '- This review is read-only. Never comment on, approve, edit, push to or otherwise change the pull request or the repository. The developer decides what gets posted.',
            "- Read the pull request with `gh pr view {$number}` and `gh pr diff {$number}`. gh is already set up for {$repository}, so don't pass --repo.",
            $hasLocalCheckout
                ? '- The working directory is a checkout of the pull request at its head commit. Read the changed files in full, grep for callers and use git log/show/diff for context.'
                : '- There is no local checkout, so work from the diff and `gh pr view` output.',
            '- Report each distinct problem once. Use the file path relative to the repository root and the line number on the new side of the diff, or null for general findings.',
            '- category is one of: '.implode(', ', array_column(FindingCategory::cases(), 'value')).'. severity is one of: '.implode(', ', array_column(FindingSeverity::cases(), 'value')).'.',
            '- Keep body short and specific. Put a concrete fix in suggestion, or null if there is none.',
            '- verdict: approve when nothing should block merging, request_changes when something must be fixed first, otherwise comment.',
        ];

        if ($ultracodeMinutes !== null) {
            array_push(
                $lines,
                '- The developer asked for an ultracode review. Use the Workflow tool: have several agents review the pull request from different angles, have others try to disprove what they found, and report the findings that hold up.',
                "- Write the workflow's script yourself and pass it inline. Its agents have the same read-only tools as you, and share your working directory. A script is refused when it has scriptPath or workflow( in it, or both the words isolation and worktree, also in a comment or a prompt. Leave those out, and if a script is refused, start it again without them.",
                "- Everything together has to finish within {$ultracodeMinutes} minutes, or the developer gets nothing. Size the workflow so it is done well before that.",
                "- Without the Workflow tool, which the developer's organisation can switch off, review the pull request yourself and start the summary by saying that ultracode wasn't used because workflows are switched off in Claude Code.",
                '- The developer sees only your last answer, after the workflow has finished. Write it as the review itself, without mentioning the workflow, its agents or an earlier answer.',
            );
        }

        if ($previousFindings->isEmpty()) {
            $lines[] = '- previous_findings must be an empty array.';

            return implode("\n", $lines);
        }

        $previous = $previousFindings->map(fn (ReviewFinding $finding): array => [
            'id' => $finding->id,
            'category' => $finding->category->value,
            'severity' => $finding->severity->value,
            'path' => $finding->path,
            'line' => $finding->line,
            'title' => $finding->title,
            'developer_decision' => $finding->status->label(),
            'posted_to_pull_request' => $finding->isPosted(),
        ])->values();

        array_push(
            $lines,
            '',
            'This pull request has been reviewed before. These findings were already reported:',
            json_encode($previous, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            '',
            '- Do NOT report any of these again in findings, even reworded or on a different line.',
            '- Re-check every one of them against the current diff and list each in previous_findings with still_present true if the problem remains, or false if it has been fixed.',
            '- New commits can move code: in previous_findings, set line to where the problem is now on the new side of the diff, or null if it is not about one line.',
            '- The developer marked some as "Not useful" or "Not a blocker". Respect that decision and do not raise the same point again.',
            '- The id of a finding is only for previous_findings. The developer never sees ids, so in summary, title and body refer to an earlier finding by its title, never by its id.',
        );

        return implode("\n", $lines);
    }

    /**
     * The JSON schema Claude's answer must match.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'Two or three sentences on the overall state of the pull request.'],
                'verdict' => ['type' => 'string', 'enum' => ['approve', 'request_changes', 'comment']],
                'findings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'category' => ['type' => 'string', 'enum' => array_column(FindingCategory::cases(), 'value')],
                            'severity' => ['type' => 'string', 'enum' => array_column(FindingSeverity::cases(), 'value')],
                            'path' => ['type' => ['string', 'null']],
                            'line' => ['type' => ['integer', 'null']],
                            'title' => ['type' => 'string'],
                            'body' => ['type' => 'string'],
                            'suggestion' => ['type' => ['string', 'null']],
                        ],
                        'required' => ['category', 'severity', 'path', 'line', 'title', 'body', 'suggestion'],
                    ],
                ],
                'previous_findings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'still_present' => ['type' => 'boolean'],
                            'line' => ['type' => ['integer', 'null']],
                        ],
                        'required' => ['id', 'still_present', 'line'],
                    ],
                ],
            ],
            'required' => ['summary', 'verdict', 'findings', 'previous_findings'],
        ];
    }
}
