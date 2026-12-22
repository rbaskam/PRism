<?php

namespace App\Services\Github;

/**
 * Which lines of a pull request's files GitHub accepts comments on: the ones its diff shows, which are the changed
 * lines and the few unchanged ones around them.
 */
class DiffLines
{
    /**
     * Line numbers as keys, per path and side (LEFT for the old version, RIGHT for the new one).
     *
     * @var array<string, array{LEFT: array<int, true>, RIGHT: array<int, true>}>
     */
    private array $lines = [];

    /**
     * @param  list<array<string, mixed>>  $files  Changed files with their patches, as GithubClient::pullRequestFiles() returns them.
     */
    public function __construct(array $files)
    {
        foreach ($files as $file) {
            $this->lines[(string) $file['path']] = self::linesInPatch((string) ($file['patch'] ?? ''));
        }
    }

    /**
     * Whether a comment, shaped for GitHub's "create a review" API, sits on lines the diff shows.
     *
     * @param  array{path: string, line: int, side?: string, start_line?: int}  $comment
     */
    public function includes(array $comment): bool
    {
        $lines = $this->lines[$comment['path']][$comment['side'] ?? 'RIGHT'] ?? [];

        return isset($lines[$comment['line']], $lines[$comment['start_line'] ?? $comment['line']]);
    }

    /**
     * @return array{LEFT: array<int, true>, RIGHT: array<int, true>}
     */
    private static function linesInPatch(string $patch): array
    {
        $lines = ['LEFT' => [], 'RIGHT' => []];
        $old = 0;
        $new = 0;

        foreach (explode("\n", $patch) as $line) {
            if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $matches)) {
                [$old, $new] = [(int) $matches[1], (int) $matches[2]];

                continue;
            }

            $marker = $line[0] ?? '';

            if ($marker === '-' || $marker === ' ') {
                $lines['LEFT'][$old++] = true;
            }

            if ($marker === '+' || $marker === ' ') {
                $lines['RIGHT'][$new++] = true;
            }
        }

        return $lines;
    }
}
