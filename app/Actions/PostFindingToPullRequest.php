<?php

namespace App\Actions;

use App\Models\ReviewFinding;
use App\Services\Github\CommentedCode;
use App\Services\Github\GithubClient;
use Illuminate\Http\Client\RequestException;

/**
 * Writes a finding to its pull request: on the diff line when possible, otherwise as a conversation comment.
 */
class PostFindingToPullRequest
{
    public function __construct(
        private readonly GithubClient $github,
        private readonly CommentedCode $code,
    ) {}

    /**
     * A finding that is already on the pull request is left as it is, so it's never posted twice.
     */
    public function handle(ReviewFinding $finding, string $body): ReviewFinding
    {
        if ($finding->isPosted()) {
            return $finding;
        }

        $comment = $finding->path !== null && $finding->line !== null ? $this->commentOnLine($finding, $body) : null;

        if ($comment === null) {
            $pullRequest = $finding->pullRequest;
            $location = $finding->path ? "`{$finding->path}".($finding->line ? ":{$finding->line}" : '')."`\n\n" : '';
            $comment = $this->github->createIssueComment($pullRequest->repository->full_name, $pullRequest->number, $location.$body);
        }

        $finding->markPosted($comment['html_url'] ?? null, $comment['id'] ?? null);

        return $finding;
    }

    /**
     * Comment on the finding's line in the commit Claude last saw it in, as newer ones can have moved it. A force push
     * takes that commit off the pull request; the latest one then does as well while it has the same code on that line.
     *
     * @return array<string, mixed>|null GitHub's answer, or null when it can't show the comment on the line.
     */
    private function commentOnLine(ReviewFinding $finding, string $body): ?array
    {
        $seenIn = $finding->commitSha();
        $latest = $finding->pullRequest->head_sha;
        $comment = $seenIn === null ? null : $this->commentOnCommit($finding, $body, $seenIn);

        if ($comment !== null || $latest === null || $latest === $seenIn) {
            return $comment;
        }

        return $seenIn === null || $this->code->isSameIn($finding->pullRequest->repository->full_name, $finding->toReviewComment(), $seenIn, $latest)
            ? $this->commentOnCommit($finding, $body, $latest)
            : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function commentOnCommit(ReviewFinding $finding, string $body, string $commitSha): ?array
    {
        $pullRequest = $finding->pullRequest;

        try {
            return $this->github->createReviewComment($pullRequest->repository->full_name, $pullRequest->number, $commitSha, (string) $finding->path, (int) $finding->line, $body);
        } catch (RequestException $exception) {
            return GithubClient::isUnprocessable($exception) ? null : throw $exception;
        }
    }
}
