<?php

use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Services\AppSettings;
use App\Services\Claude\ClaudeCode;
use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeResult;
use App\Services\Git\Git;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function () {
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::CLAUDE_BINARY_PATH, PHP_BINARY);
    Process::fake(['*' => Process::result(json_encode([
        'type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => '', 'structured_output' => ['answer' => 'ok'],
    ]))]);
});

/**
 * The values given to an option that takes a list, such as --allowedTools.
 *
 * @param  list<string>  $command
 * @return list<string>
 */
function optionValues(array $command, string $option): array
{
    $values = [];

    for ($index = array_search($option, $command, true) + 1; $index < count($command) && ! str_starts_with($command[$index], '--'); $index++) {
        $values[] = $command[$index];
    }

    return $values;
}

function runClaude(?string $workingDirectory = null, ?ClaudeEffort $effort = null, bool $ultracode = false): ClaudeResult
{
    return app(ClaudeCode::class)->run(
        'Review it', ['type' => 'object'], workingDirectory: $workingDirectory, githubToken: 'ghp_test', repository: 'acme/app', effort: $effort, ultracode: $ultracode,
    );
}

/**
 * The value given to an option of the review itself, not of the check which version of Claude Code this is.
 */
function claudeOption(PendingProcess $process, string $option): ?string
{
    return in_array($option, $process->command, true) ? optionValues($process->command, $option)[0] : null;
}

it("never loads the pull request's own Claude Code settings, and turns hooks off", function () {
    runClaude(sys_get_temp_dir());

    Process::assertRan(function (PendingProcess $process): bool {
        $command = $process->command;
        $settings = json_decode($command[array_search('--settings', $command) + 1], true);

        return $command[array_search('--setting-sources', $command) + 1] === 'user'
            && $settings['disableAllHooks'] === true
            && $settings['permissions']['blockReadsOutsideWorkingDirectories'] === true
            && in_array('--strict-mcp-config', $command, true)
            && $command[array_search('--permission-mode', $command) + 1] === 'dontAsk';
    });
});

it('only lets Claude read files in the working directory and never fetch', function () {
    runClaude();

    Process::assertRan(function (PendingProcess $process): bool {
        $allowed = optionValues($process->command, '--allowedTools');

        return in_array('Read(./**)', $allowed, true)
            && array_intersect(['Read', 'Grep', 'Glob', 'Edit', 'Write'], $allowed) === []
            && collect($allowed)->every(fn (string $rule): bool => ! str_contains($rule, 'fetch') && ! str_starts_with($rule, 'Edit'));
    });
});

it('denies commands that point gh at another repository or make git run programs and write files', function () {
    runClaude();

    Process::assertRan(function (PendingProcess $process): bool {
        $denied = optionValues($process->command, '--disallowedTools');

        return array_diff([
            'Bash(gh * --repo*)',
            'Bash(gh * -R*)',
            'Bash(gh * --hostname*)',
            'Bash(git -c*)',
            'Bash(git * --output*)',
            'Bash(git * --upload-pack*)',
            'Bash(git fetch *)',
        ], $denied) === [];
    });
});

it('points gh at the pull request repository and runs git without hooks', function () {
    runClaude();

    Process::assertRan(fn (PendingProcess $process): bool => $process->environment['GH_REPO'] === 'acme/app'
        && $process->environment['GH_TOKEN'] === 'ghp_test'
        && $process->environment['GIT_CONFIG_KEY_0'] === 'core.hooksPath'
        && $process->environment['GIT_CONFIG_VALUE_0'] === Git::emptyHooksDirectory()
        && is_dir($process->environment['GIT_CONFIG_VALUE_0'])
        && glob($process->environment['GIT_CONFIG_VALUE_0'].'/*') === []);
});

it("keeps PRism's own secrets out of Claude's environment", function () {
    putenv('NATIVEPHP_SECRET=native-secret');
    $_ENV['NATIVEPHP_API_URL'] = 'http://127.0.0.1:4000/api/';
    $_ENV['PRISM_GIT_TOKEN'] = 'ghp_test';

    try {
        runClaude();
    } finally {
        putenv('NATIVEPHP_SECRET');
        unset($_ENV['NATIVEPHP_API_URL'], $_ENV['PRISM_GIT_TOKEN']);
    }

    Process::assertRan(fn (PendingProcess $process): bool => $process->environment['NATIVEPHP_SECRET'] === false
        && $process->environment['NATIVEPHP_API_URL'] === false
        && $process->environment['PRISM_GIT_TOKEN'] === false
        && $process->environment['APP_KEY'] === false);
});

it('runs Claude in its own empty workspace when there is no checkout', function () {
    runClaude();

    Process::assertRan(fn (PendingProcess $process): bool => $process->path === storage_path('app/claude-workspace'));
});

it('gives Claude the time left before a deadline, within limits', function (int $secondsLeft, int $expected) {
    $this->freezeTime();

    expect(ClaudeCode::timeoutBefore(now()->addSeconds($secondsLeft), 1500))->toBe($expected);
})->with([
    'plenty of time' => [3000, 1500],
    'less than the maximum' => [900, 900],
    'almost none' => [10, ClaudeCode::MINIMUM_TIMEOUT_SECONDS],
]);

it('says how long Claude had when it runs out of time, instead of showing the whole command', function () {
    Process::fake(fn () => throw new ProcessTimedOutException(
        new SymfonyProcessTimedOutException(new SymfonyProcess(['claude', '-p']), SymfonyProcessTimedOutException::TYPE_GENERAL),
        Process::result(),
    ));

    expect(fn () => app(ClaudeCode::class)->run('Review it', ['type' => 'object'], timeoutSeconds: 540))
        ->toThrow(ClaudeException::class, 'Claude Code did not finish within 9 minutes.');
});

it('works at the effort from the settings, unless another one is picked for this run', function (?string $setting, ?ClaudeEffort $picked, string $expected) {
    app(AppSettings::class)->set(AppSettings::CLAUDE_EFFORT, $setting);

    runClaude(effort: $picked);

    // An effort in the environment would win over the one given here.
    Process::assertRan(fn (PendingProcess $process): bool => claudeOption($process, '--effort') === $expected
        && $process->environment['CLAUDE_CODE_EFFORT_LEVEL'] === false);
})->with([
    'nothing chosen' => [null, null, 'medium'],
    'chosen in the settings' => ['high', null, 'high'],
    'picked for this run' => ['high', ClaudeEffort::ExtraHigh, 'xhigh'],
]);

it('only has several agents work on the prompt when asked to', function () {
    runClaude();

    Process::assertRan(fn (PendingProcess $process): bool => claudeOption($process, '--tools') === 'Bash,Read,Grep,Glob'
        && json_decode(claudeOption($process, '--settings'), true)['ultracode'] === false);
    Process::assertRanTimes(fn (): bool => true, 1);
});

describe('with ultracode', function () {
    beforeEach(function () {
        $this->answer = fn (): string => json_encode([
            'type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => '', 'structured_output' => ['answer' => 'ok'], 'total_cost_usd' => 9.5, 'duration_ms' => 4000,
        ]);
        $this->fakeClaude = fn (string $version = '2.1.356 (Claude Code)', string $errorOutput = '') => Process::fake(
            fn (PendingProcess $process) => in_array('--version', $process->command, true)
                ? Process::result($version)
                : Process::result(($this->answer)(), $errorOutput),
        );
    });

    it('lets Claude start agents that are held to the same rules, from a script it wrote itself', function () {
        ($this->fakeClaude)();

        runClaude(ultracode: true);

        Process::assertRan(function (PendingProcess $process): bool {
            $allowed = optionValues($process->command, '--allowedTools');
            $denied = optionValues($process->command, '--disallowedTools');
            $settings = json_decode((string) claudeOption($process, '--settings'), true);

            return claudeOption($process, '--tools') === 'Bash,Read,Grep,Glob,Workflow'
                && $allowed === [...ClaudeCode::READ_ONLY_COMMANDS, 'Workflow']
                && array_diff([
                    ...ClaudeCode::DENIED_COMMANDS,
                    'Workflow(scriptPath:*)',
                    'Workflow(name:*)',
                    'Workflow(script:*scriptPath*)',
                    'Workflow(script:*workflow(*)',
                    'Workflow(script:*isolation*worktree*)',
                    'Workflow(script:*worktree*isolation*)',
                ], $denied) === []
                && claudeOption($process, '--permission-mode') === 'dontAsk'
                && $settings === [...ClaudeCode::SETTINGS, 'ultracode' => true, 'enableWorkflows' => true];
        });
    });

    it('waits for the agents however long they take, and says how long it all took', function () {
        Sleep::fake(syncWithCarbon: true);
        $this->freezeTime();
        Process::fake(fn (PendingProcess $process) => in_array('--version', $process->command, true)
            ? Process::result('2.1.356 (Claude Code)')
            : Process::describe()->output(($this->answer)())->iterations(12 * 60 * ClaudeCode::POLLS_PER_CHECK));

        $result = app(ClaudeCode::class)->run('Review it', ['type' => 'object'], timeoutSeconds: 3300, keepRunning: fn (): bool => true, ultracode: true);

        // Claude Code itself only says how long the last turn took: four seconds.
        expect($result->durationMs)->toBe(12 * 60 * 1000)
            ->and($result->costUsd)->toBe(9.5);
        Process::assertRan(fn (PendingProcess $process): bool => $process->environment['CLAUDE_CODE_PRINT_BG_WAIT_CEILING_MS'] === '0');
    });

    it('does not take what Claude said while its agents were still working for the answer', function () {
        ($this->fakeClaude)(errorOutput: 'Background tasks still running 600s after the last turn (workflow "Review"); stopping them.');

        expect(fn () => runClaude(ultracode: true))->toThrow(ClaudeException::class, "Claude Code stopped before Claude's agents had finished");
    });

    it('asks for a newer Claude Code before spending anything when this one would lose the answer', function () {
        ($this->fakeClaude)(version: '2.1.352 (Claude Code)');

        expect(fn () => runClaude(ultracode: true))->toThrow(ClaudeException::class, 'Ultracode needs Claude Code 2.1.353 or later, and this is 2.1.352.');

        Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('-p', $process->command, true));
    });

    it('goes ahead with a version that works, or one it cannot read', function (string $version) {
        ($this->fakeClaude)(version: $version);

        expect(runClaude(ultracode: true)->structuredOutput)->toBe(['answer' => 'ok']);
    })->with(['2.1.353 (Claude Code)', '2.2.0 (Claude Code)', '']);

    it('goes ahead when Claude Code is too busy to say its version', function () {
        Process::fake(fn (PendingProcess $process) => in_array('--version', $process->command, true)
            ? throw new RuntimeException('The process exceeded the timeout of 20 seconds.')
            : Process::result(($this->answer)()));

        expect(runClaude(ultracode: true)->structuredOutput)->toBe(['answer' => 'ok']);
    });
});
