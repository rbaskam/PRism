<?php

use App\Services\Git\Git;
use App\Services\Git\GitException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

it('reads the GitHub repository from a remote URL', function (string $url, ?string $expected) {
    expect(Git::parseGithubRemote($url))->toBe($expected);
})->with([
    'ssh' => ['git@github.com:acme/billing-api.git', 'acme/billing-api'],
    'https' => ['https://github.com/acme/billing-api.git', 'acme/billing-api'],
    'https without .git' => ['https://github.com/acme/billing-api', 'acme/billing-api'],
    'ssh url form' => ['ssh://git@github.com/acme/billing-api.git', 'acme/billing-api'],
    'not github' => ['git@gitlab.com:acme/billing-api.git', null],
]);

it('runs every git command without hooks, symlinks or PRism secrets', function () {
    Process::fake(['*' => Process::result('')]);
    putenv('NATIVEPHP_SECRET=native-secret');

    try {
        app(Git::class)->hasUncommittedChanges(sys_get_temp_dir());
    } finally {
        putenv('NATIVEPHP_SECRET');
    }

    Process::assertRan(fn (PendingProcess $process): bool => $process->environment['GIT_CONFIG_COUNT'] === '2'
        && $process->environment['GIT_CONFIG_KEY_0'] === 'core.hooksPath'
        && $process->environment['GIT_CONFIG_VALUE_0'] === Git::emptyHooksDirectory()
        && $process->environment['GIT_CONFIG_KEY_1'] === 'core.symlinks'
        && $process->environment['GIT_CONFIG_VALUE_1'] === 'false'
        && $process->environment['NATIVEPHP_SECRET'] === false
        && ($process->environment['PRISM_GIT_TOKEN'] ?? false) === false);
});

it("fetches a pull request's head into its own ref and checks it is the synced commit", function () {
    Process::fake(['*rev-parse*' => Process::result("abc123\n"), '*' => Process::result('')]);

    $commit = app(Git::class)->fetchPullRequestHead(sys_get_temp_dir(), 'acme/app', 7, 'ghp_test', 'abc123');

    expect($commit)->toBe('abc123');
    Process::assertRan(fn (PendingProcess $process): bool => in_array('+pull/7/head:refs/prism/pr-7', $process->command, true)
        && in_array('--no-write-fetch-head', $process->command, true)
        && $process->environment['PRISM_GIT_TOKEN'] === 'ghp_test');
    Process::assertRan(fn (PendingProcess $process): bool => in_array('refs/prism/pr-7^{commit}', $process->command, true));
    Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('FETCH_HEAD', $process->command, true));
});

it('refuses a pull request head that is not the synced commit', function () {
    Process::fake(['*rev-parse*' => Process::result("def456\n"), '*' => Process::result('')]);

    expect(fn () => app(Git::class)->fetchPullRequestHead(sys_get_temp_dir(), 'acme/app', 7, 'ghp_test', 'abc123'))
        ->toThrow(GitException::class, 'Pull request #7 has new commits since PRism last synced it (GitHub has def456, PRism expected abc123).');
});

it('pushes the approved commit, never HEAD, and refuses anything that is not a commit SHA', function () {
    Process::fake(['*' => Process::result('')]);
    $sha = str_repeat('b', 40);

    app(Git::class)->push(sys_get_temp_dir(), 'acme/app', $sha, 'feature/billing', 'ghp_test');

    Process::assertRan(fn (PendingProcess $process): bool => in_array("{$sha}:refs/heads/feature/billing", $process->command, true)
        && in_array('https://github.com/acme/app.git', $process->command, true)
        && ! str_contains(implode(' ', $process->command), 'ghp_test'));
    expect(fn () => app(Git::class)->push(sys_get_temp_dir(), 'acme/app', 'HEAD', 'feature/billing', 'ghp_test'))
        ->toThrow(GitException::class);
});

it('reads a change as git\'s own patch, whatever the user\'s git settings and the files\' encoding', function () {
    $repository = sys_get_temp_dir().'/prism-git-'.Str::random(8);
    File::ensureDirectoryExists($repository);
    $git = app(Git::class);
    $identity = ['-c', 'commit.gpgsign=false', '-c', 'user.name=Octocat', '-c', 'user.email=octocat@example.com'];

    try {
        $git->run($repository, ['init', '--quiet']);
        $git->run($repository, [...$identity, 'commit', '--quiet', '--allow-empty', '-m', 'Start']);
        $base = $git->head($repository);
        // "café" in Latin-1, which isn't valid UTF-8.
        file_put_contents("{$repository}/menu.txt", "caf\xe9\n");
        $git->run($repository, ['add', '--all']);
        $git->run($repository, [...$identity, 'commit', '--quiet', '-m', 'Add a menu']);
        // A diff tool that prints nothing, paths without a/ and b/, and untracked files left out of the status.
        $git->run($repository, ['config', 'diff.external', 'true']);
        $git->run($repository, ['config', 'diff.noprefix', 'true']);
        $git->run($repository, ['config', 'status.showUntrackedFiles', 'no']);
        file_put_contents("{$repository}/new.txt", "new\n");

        $diff = $git->diffSince($repository, $base);

        expect($diff['diff'])->toContain('diff --git a/menu.txt b/menu.txt')->toContain('+caf')
            ->and(json_encode($diff))->toBeString()
            ->and($diff['files_changed'])->toBe(1)
            ->and($git->hasUncommittedChanges($repository))->toBeTrue();
    } finally {
        File::deleteDirectory($repository);
    }
});
