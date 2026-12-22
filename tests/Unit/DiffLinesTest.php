<?php

use App\Services\Github\DiffLines;

it('knows which lines a diff shows on each side', function (array $comment, bool $isIncluded) {
    $diff = new DiffLines([
        ['path' => 'a.php', 'patch' => "@@ -10,3 +10,3 @@ class A\n same\n-old\n+new\n same\n\\ No newline at end of file\n@@ -40 +40,2 @@\n end\n+more"],
        ['path' => 'image.png', 'patch' => null],
    ]);

    expect($diff->includes(['path' => 'a.php', ...$comment]))->toBe($isIncluded);
})->with([
    'an added line' => [['line' => 11, 'side' => 'RIGHT'], true],
    'the new side by default' => [['line' => 41], true],
    'a removed line' => [['line' => 11, 'side' => 'LEFT'], true],
    'after the last hunk on the old side' => [['line' => 41, 'side' => 'LEFT'], false],
    'between two hunks' => [['line' => 20], false],
    'a range inside a hunk' => [['line' => 12, 'start_line' => 10], true],
    'a range that starts before the hunk' => [['line' => 12, 'start_line' => 8], false],
    'a file without a patch' => [['path' => 'image.png', 'line' => 1], false],
    'a file that is not in the diff' => [['path' => 'b.php', 'line' => 11], false],
]);
