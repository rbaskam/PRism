<?php

namespace App\Http\Resources;

use App\Enums\CodeChangeTarget;
use App\Enums\FindingSeverity;
use App\Models\PullRequest;
use App\Services\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PullRequest
 */
class PullRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'repository' => $this->whenLoaded('repository', fn (): array => [
                'id' => $this->repository->id,
                'full_name' => $this->repository->full_name,
                'name' => $this->repository->name,
                'owner' => $this->repository->owner,
                'has_custom_review_prompt' => $this->repository->hasCustomReviewPrompt(),
            ]),
            'number' => $this->number,
            'title' => $this->title,
            'html_url' => $this->html_url,
            'state' => $this->state,
            'is_draft' => $this->is_draft,
            'author_login' => $this->author_login,
            'author_avatar_url' => $this->author_avatar_url,
            'head_ref' => $this->head_ref,
            'base_ref' => $this->base_ref,
            'head_sha' => $this->head_sha,
            'is_cross_repository' => $this->is_cross_repository,
            'head_repository' => $this->head_repository,
            // Why "Fix with Claude" can't send changes to each target (e.g. for a fork), or null when it can.
            'code_change_refusals' => collect(CodeChangeTarget::cases())
                ->mapWithKeys(fn (CodeChangeTarget $target): array => [$target->value => $this->codeChangeRefusal($target)])
                ->all(),
            'additions' => $this->additions,
            'deletions' => $this->deletions,
            'changed_files' => $this->changed_files,
            'comments_count' => $this->comments_count,
            'review_decision' => $this->review_decision,
            'checks_state' => $this->checks_state,
            'mergeable' => $this->mergeable,
            'attention' => $this->attention()->value,
            'my_review_state' => $this->my_review_state?->value,
            'my_review_submitted_at' => $this->my_review_submitted_at?->toIso8601String(),
            // Since when it has waited for the user's review, where that is known.
            'awaiting_review_since' => $this->awaitingReviewSince()?->toIso8601String(),
            'has_commits_since_my_review' => $this->hasCommitsSinceMyReview(),
            'has_unsubmitted_review' => $this->hasUnsubmittedReview(),
            'snoozed_until' => $this->isSnoozed() ? $this->snoozed_until?->toIso8601String() : null,
            'is_review_requested_from_me' => $this->is_review_requested_from_me,
            'is_review_requested_directly' => $this->is_review_requested_directly,
            'requested_via_teams' => $this->requested_via_teams ?? [],
            // Only while the user keeps these pull requests on My pull requests, so nothing changes when they don't.
            'answered_team_requests' => app(AppSettings::class)->keepsAnsweredTeamRequests() ? ($this->answered_team_requests ?? []) : [],
            'requested_reviewers' => $this->requested_reviewers ?? [],
            'labels' => $this->labels ?? [],
            'is_authored_by_me' => $this->is_authored_by_me,
            'is_assigned_to_me' => $this->is_assigned_to_me,
            'open_findings_count' => $this->whenCounted('open_findings_count'),
            'unread_findings_count' => $this->whenCounted('unread_findings_count'),
            // How many open findings there are of each severity, most severe first, where a list loaded them.
            'open_findings_by_severity' => $this->whenCounted('open_critical_findings_count', fn (): array => collect(FindingSeverity::cases())
                ->mapWithKeys(fn (FindingSeverity $severity): array => [$severity->value => (int) $this->resource->getAttribute("open_{$severity->value}_findings_count")])
                ->all()),
            'has_unseen_findings' => $this->hasUnseenFindings(),
            // Resolved here: a resource left inside the array would reach the page wrapped in a "data" key.
            'latest_review_run' => $this->whenLoaded('latestReviewRun', fn (): ?array => $this->latestReviewRun === null
                ? null
                : ReviewRunResource::make($this->latestReviewRun)->resolve($request)),
            'created_at' => $this->github_created_at?->toIso8601String(),
            'updated_at' => $this->github_updated_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'merged_at' => $this->merged_at?->toIso8601String(),
            'synced_at' => $this->synced_at?->toIso8601String(),
        ];
    }
}
