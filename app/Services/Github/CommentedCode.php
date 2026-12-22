<?php

namespace App\Services\Github;

/**
 * Compares the code a comment is about between two commits. A line number only means something in the commit it was
 * read in: a newer commit can have other code on that line.
 */
class CommentedCode
{
    public function __construct(private readonly GithubClient $github) {}

    /**
     * Whether the lines a comment is about read the same in another commit, so the comment can go there instead.
     *
     * @param  array{path: string, line: int, side?: string, start_line?: int}  $comment  As GitHub's "create a review" API takes it.
     */
    public function isSameIn(string $repository, array $comment, string $writtenOn, string $commitSha): bool
    {
        $before = $this->github->fileAt($repository, $comment['path'], $writtenOn);
        $after = $before === null ? null : $this->github->fileAt($repository, $comment['path'], $commitSha);

        if ($before === null || $after === null) {
            return false;
        }

        // Removed lines are numbered in the version from before the pull request. That only stands still for sure while
        // the file does.
        if (($comment['side'] ?? 'RIGHT') === 'LEFT') {
            return $before === $after;
        }

        return self::lines($before, $comment) === self::lines($after, $comment);
    }

    /**
     * @param  array{line: int, start_line?: int}  $comment
     * @return list<string>
     */
    private static function lines(string $file, array $comment): array
    {
        $start = $comment['start_line'] ?? $comment['line'];

        return array_slice(explode("\n", str_replace("\r\n", "\n", $file)), $start - 1, $comment['line'] - $start + 1);
    }
}
