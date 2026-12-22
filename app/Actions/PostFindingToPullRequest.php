<?php

namespace App\Actions;

use App\Enums\FindingStatus;
use App\Models\ReviewFinding;
use App\Services\Github\GithubClient;
use Illuminate\Http\Client\RequestException;

/**
 * Writes a finding to its pull request: on the diff line when possible, otherwise as a conversation comment.
 */
class PostFindingToPullRequest
{
    public function __construct(private readonly GithubClient $github) {}

    /**
     * A finding that is already on the pull request is left as it is, so it's never posted twice.
     */
    public function handle(ReviewFinding $finding, string $body): ReviewFinding
    {
        if ($finding->posted_at !== null) {
            return $finding;
        }

        $pullRequest = $finding->pullRequest;
        $repository = $pullRequest->repository->full_name;
        $comment = null;

        if ($finding->path !== null && $finding->line !== null) {
            foreach ($this->commits($finding) as $commitSha) {
                try {
                    $comment = $this->github->createReviewComment($repository, $pullRequest->number, $commitSha, $finding->path, $finding->line, $body);

                    break;
                } catch (RequestException $exception) {
                    if (! GithubClient::isUnprocessable($exception)) {
                        throw $exception;
                    }
                }
            }
        }

        if ($comment === null) {
            $location = $finding->path ? "`{$finding->path}".($finding->line ? ":{$finding->line}" : '')."`\n\n" : '';
            $comment = $this->github->createIssueComment($repository, $pullRequest->number, $location.$body);
        }

        $finding->update([
            'github_comment_id' => $comment['id'] ?? null,
            'github_comment_url' => $comment['html_url'] ?? null,
            'posted_at' => now(),
            'status' => $finding->status === FindingStatus::New ? FindingStatus::Read : $finding->status,
        ]);

        return $finding;
    }

    /**
     * The commits to try the comment on. The finding's line is from the commit Claude last saw it in, and newer ones
     * can have moved it. The latest commit comes second, for when a force push took that one off the pull request.
     *
     * @return list<string>
     */
    private function commits(ReviewFinding $finding): array
    {
        $reviewRun = $finding->lastSeenReviewRun ?? $finding->reviewRun;

        return array_values(array_unique(array_filter([$reviewRun->head_sha, $finding->pullRequest->head_sha])));
    }
}
