<?php

use App\Enums\AiTaskStatus;
use App\Enums\AlertType;
use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Jobs\RunPullRequestReview;
use App\Models\Alert;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use App\Services\Claude\ClaudeCode;
use App\Services\Claude\ClaudeException;
use App\Services\Git\Git;
use App\Services\Git\PullRequestCheckout;
use Illuminate\Process\PendingProcess;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/**
 * @param  array<string, mixed>  $structuredOutput
 */
function claudeOutput(array $structuredOutput): string
{
    return json_encode([
        'type' => 'result',
        'subtype' => 'success',
        'is_error' => false,
        'result' => json_encode($structuredOutput),
        'structured_output' => $structuredOutput,
        'total_cost_usd' => 0.4321,
        'duration_ms' => 95000,
        'session_id' => 'session-123',
    ]);
}

function connectClaude(ClaudeAuthMode $mode = ClaudeAuthMode::CliLogin, ?string $credential = null): void
{
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, $mode->value);
    $settings->set(AppSettings::CLAUDE_BINARY_PATH, PHP_BINARY);
    $settings->setSecret(AppSettings::CLAUDE_CREDENTIAL, $credential);
}

it('runs Claude Code read-only and records the findings', function () {
    GithubAccount::factory()->create(['token' => 'gho_secret']);
    connectClaude();
    $run = ReviewRun::factory()->queued()->create(['prompt' => 'Review PR #7']);
    Process::fake(['*' => Process::result(claudeOutput([
        'summary' => 'One bug.',
        'verdict' => 'request_changes',
        'findings' => [['category' => 'bug', 'severity' => 'high', 'path' => 'app/Foo.php', 'line' => 3, 'title' => 'Off by one', 'body' => 'Loop skips the last item.', 'suggestion' => null]],
        'previous_findings' => [],
    ]))]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh())
        ->status->toBe(AiTaskStatus::Completed)
        ->cost_usd->toBe(0.4321)
        ->duration_ms->toBe(95000)
        ->new_findings_count->toBe(1);
    expect(ReviewFinding::sole()->title)->toBe('Off by one');
    expect(Alert::sole())
        ->type->toBe(AlertType::ReviewFinished)
        ->url->toBe("/pull-requests/{$run->pull_request_id}?tab=findings");
    Process::assertRan(function (PendingProcess $process): bool {
        $command = $process->command;

        return $process->input === 'Review PR #7'
            && $process->environment['GH_TOKEN'] === 'gho_secret'
            && $command[array_search('--permission-mode', $command) + 1] === 'dontAsk'
            && $command[array_search('--tools', $command) + 1] === 'Bash,Read,Grep,Glob';
    });
});

it('passes the saved API key to Claude Code', function () {
    GithubAccount::factory()->create();
    connectClaude(ClaudeAuthMode::ApiKey, 'sk-ant-test');
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))]);

    RunPullRequestReview::dispatchSync($run);

    Process::assertRan(fn (PendingProcess $process): bool => $process->environment['ANTHROPIC_API_KEY'] === 'sk-ant-test');
});

it('marks the run failed with the reason and what it cost when Claude Code errors', function (array $result, string $error) {
    GithubAccount::factory()->create();
    connectClaude();
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => Process::result(json_encode(['type' => 'result', 'is_error' => true, 'total_cost_usd' => 5.02, 'duration_ms' => 540000, ...$result]))]);

    expect(fn () => RunPullRequestReview::dispatchSync($run))->toThrow(ClaudeException::class);

    expect($run->fresh())
        ->status->toBe(AiTaskStatus::Failed)
        ->error->toBe($error)
        ->cost_usd->toBe(5.02)
        ->duration_ms->toBe(540000);
})->with([
    'the spending limit' => [['subtype' => 'error_max_budget_usd', 'errors' => ['Reached maximum budget ($5)']], 'Claude stopped at the maximum spend set in Settings → Claude. Raise it to let Claude finish.'],
    'an error in words' => [['subtype' => 'success', 'result' => 'Usage limit reached'], 'Claude Code stopped with an error: Usage limit reached'],
    'a list of errors' => [['subtype' => 'error_during_execution', 'errors' => ['Connection lost']], 'Claude Code stopped with an error: Connection lost'],
    'only a code' => [['subtype' => 'error_max_turns', 'errors' => []], 'Claude Code stopped with an error: error_max_turns'],
]);

it('keeps what a review cost when Claude finishes without any findings to read', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => Process::result(json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'I could not read it.', 'total_cost_usd' => 0.5, 'duration_ms' => 4000]))]);

    expect(fn () => RunPullRequestReview::dispatchSync($run))->toThrow(ClaudeException::class);

    expect($run->fresh())->status->toBe(AiTaskStatus::Failed)->cost_usd->toBe(0.5)->duration_ms->toBe(4000);
});

it('reviews the commits synced while it waited in the queue, and says so', function (?string $syncedSha, string $expected) {
    GithubAccount::factory()->create();
    connectClaude();
    $pullRequest = PullRequest::factory()->create(['head_sha' => $syncedSha]);
    $run = ReviewRun::factory()->queued()->for($pullRequest)->create(['head_sha' => 'queuedsha']);
    Process::fake(['*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh()->head_sha)->toBe($expected);
})->with([
    'new commits' => ['syncedsha', 'syncedsha'],
    'no commit known' => [null, 'queuedsha'],
]);

it('reviews the commits pushed since the last sync, and brings the pull request up to date', function () {
    GithubAccount::factory()->create(['token' => 'ghp_test']);
    connectClaude();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/app', ['local_path' => sys_get_temp_dir()]))->create(['number' => 7, 'head_sha' => 'syncedsha']);
    $run = ReviewRun::factory()->queued()->for($pullRequest)->create(['head_sha' => 'syncedsha']);
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => githubPullRequestNode(['number' => 7, 'headRefOid' => 'pushedsha'])]]])]);
    Process::fake([
        '*rev-parse*refs/prism/pr-7*' => Process::result('pushedsha'),
        '*--output-format*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []])),
        '*' => Process::result(''),
    ]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh())->head_sha->toBe('pushedsha')->checkout_failed->toBeFalse()
        ->and($pullRequest->fresh()->head_sha)->toBe('pushedsha');
    Process::assertRan(fn (PendingProcess $process): bool => in_array('worktree', $process->command, true)
        && in_array('add', $process->command, true)
        && end($process->command) === 'pushedsha');
});

it('tells Claude about earlier findings and the user decisions on them', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $earlier = ReviewFinding::factory()->create(['title' => 'Race condition in sync', 'status' => 'not_blocker']);
    $run = ReviewRun::factory()->queued()->create(['pull_request_id' => $earlier->pull_request_id]);
    Process::fake(['*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))]);

    RunPullRequestReview::dispatchSync($run);

    Process::assertRan(function (PendingProcess $process): bool {
        $systemPrompt = $process->command[array_search('--append-system-prompt', $process->command) + 1];

        return str_contains($systemPrompt, 'Race condition in sync') && str_contains($systemPrompt, 'Not a blocker');
    });
});

it('tells Claude to name earlier findings by their title, since the user never sees their ids', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $earlier = ReviewFinding::factory()->create(['title' => 'Race condition in sync']);
    $run = ReviewRun::factory()->queued()->create(['pull_request_id' => $earlier->pull_request_id]);
    Process::fake(['*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))]);

    RunPullRequestReview::dispatchSync($run);

    Process::assertRan(function (PendingProcess $process) use ($earlier): bool {
        $systemPrompt = $process->command[array_search('--append-system-prompt', $process->command) + 1];

        // The id is still sent, because Claude reports each earlier finding back by it.
        return str_contains($systemPrompt, "\"id\": {$earlier->id}")
            && str_contains($systemPrompt, 'refer to an earlier finding by its title, never by its id');
    });
});

it('stops Claude as soon as the user cancels the review', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => Process::describe()
        ->output(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [['category' => 'bug', 'severity' => 'high', 'path' => 'a.php', 'line' => 1, 'title' => 'Bug', 'body' => 'b', 'suggestion' => null]], 'previous_findings' => []]))
        ->iterations(ClaudeCode::POLLS_PER_CHECK * 3)]);
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => ReviewRun::findOrFail($run->id)->cancel());

    RunPullRequestReview::dispatchSync($run);

    Sleep::assertSleptTimes(ClaudeCode::POLLS_PER_CHECK);
    expect($run->fresh()->status)->toBe(AiTaskStatus::Cancelled);
    expect(ReviewFinding::count())->toBe(0);
    expect(Alert::count())->toBe(0);
});

it('does not start Claude for a review cancelled while it waited for the worker', function () {
    connectClaude();
    $run = ReviewRun::factory()->queued()->create();
    $run->cancel();
    Process::fake();

    RunPullRequestReview::dispatchSync($run);

    Process::assertNothingRan();
    expect($run->fresh()->status)->toBe(AiTaskStatus::Cancelled);
});

it('touches the run every so often while Claude works, to show it is still going', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $this->travelTo($startedAt = now()->startOfSecond()->toImmutable());
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => Process::describe()
        ->output(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))
        ->iterations(ReviewRun::HEARTBEAT_SECONDS * ClaudeCode::POLLS_PER_CHECK * 3)]);
    Sleep::fake(syncWithCarbon: true);
    $heartbeats = [];
    Sleep::whenFakingSleep(function () use ($run, &$heartbeats): void {
        $heartbeats[] = ReviewRun::findOrFail($run->id)->updated_at->toIso8601String();
    });

    RunPullRequestReview::dispatchSync($run);

    expect(array_values(array_unique($heartbeats)))->toBe([
        $startedAt->toIso8601String(),
        $startedAt->addSeconds(ReviewRun::HEARTBEAT_SECONDS)->toIso8601String(),
        $startedAt->addSeconds(ReviewRun::HEARTBEAT_SECONDS * 2)->toIso8601String(),
    ]);
    expect($run->fresh()->status)->toBe(AiTaskStatus::Completed);
});

it('stops Claude when it runs out of time', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => Process::describe()->iterations(1501 * ClaudeCode::POLLS_PER_CHECK)]);
    Sleep::fake(syncWithCarbon: true);

    expect(fn () => RunPullRequestReview::dispatchSync($run))->toThrow(ClaudeException::class, 'did not finish within 25 minutes');

    expect($run->fresh())
        ->status->toBe(AiTaskStatus::Failed)
        ->error->toContain('25 minutes');
});

it('reviews at the effort picked for it, whatever the setting is by then', function () {
    GithubAccount::factory()->create();
    connectClaude();
    app(AppSettings::class)->set(AppSettings::CLAUDE_EFFORT, 'low');
    $run = ReviewRun::factory()->queued()->create(['effort' => ClaudeEffort::ExtraHigh]);
    Process::fake(['*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))]);

    RunPullRequestReview::dispatchSync($run);

    Process::assertRan(fn (PendingProcess $process): bool => $process->command[array_search('--effort', $process->command) + 1] === 'xhigh');
    Process::assertDidntRun(fn (PendingProcess $process): bool => str_contains(implode(' ', $process->command), 'Workflow'));
});

it('gives an ultracode review an hour, keeps its job from the other runners all that time, and records how long it took', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $run = ReviewRun::factory()->queued()->create(['ultracode' => true]);
    $minutes = 50;
    Process::fake([
        '*--version*' => Process::result('2.1.356 (Claude Code)'),
        '*' => Process::describe()
            ->output(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]))
            ->iterations($minutes * 60 * ClaudeCode::POLLS_PER_CHECK),
    ]);
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    $longestHeld = 0;
    Sleep::whenFakingSleep(function () use (&$longestHeld): void {
        $longestHeld = max($longestHeld, now()->getTimestamp() - DB::table('jobs')->value('reserved_at'));
    });
    RunPullRequestReview::dispatch($run)->onConnection('database');

    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'reviews', '--once' => true])->assertSuccessful();

    expect($run->fresh())
        ->status->toBe(AiTaskStatus::Completed)
        ->duration_ms->toBe($minutes * 60 * 1000);
    expect($longestHeld)->toBeLessThanOrEqual(ReviewRun::HEARTBEAT_SECONDS + 1);
    expect(DB::table('jobs')->count())->toBe(0);
    Process::assertRan(function (PendingProcess $process): bool {
        $systemPrompt = $process->command[array_search('--append-system-prompt', $process->command) + 1];

        return str_contains($systemPrompt, 'Use the Workflow tool')
            && str_contains($systemPrompt, 'finish within 55 minutes')
            && str_contains($systemPrompt, 'refused when it has scriptPath or workflow( in it, or both the words isolation and worktree')
            && str_contains($systemPrompt, "saying that ultracode wasn't used");
    });
});

it('leaves a cancelled review alone when the queue gives up on its job', function () {
    $run = ReviewRun::factory()->running()->create(['status' => AiTaskStatus::Cancelled]);

    (new RunPullRequestReview($run))->failed(new MaxAttemptsExceededException('Attempted too many times.'));

    expect($run->fresh()->status)->toBe(AiTaskStatus::Cancelled);
    expect(Alert::count())->toBe(0);
});

it('reviews a worktree of the local checkout at the commit PRism last synced', function () {
    GithubAccount::factory()->create(['token' => 'ghp_test']);
    connectClaude();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/app', ['local_path' => sys_get_temp_dir()]))->create(['number' => 7, 'head_sha' => 'abc123']);
    $run = ReviewRun::factory()->queued()->for($pullRequest)->create(['head_sha' => 'queuedsha']);
    Process::fake([
        '*rev-parse*refs/prism/pr-7*' => Process::result('abc123'),
        '*--output-format*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []])),
        '*' => Process::result(''),
    ]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh()->status)->toBe(AiTaskStatus::Completed);
    Process::assertRan(fn (PendingProcess $process): bool => in_array('worktree', $process->command, true)
        && in_array('add', $process->command, true)
        && end($process->command) === 'abc123');
    Process::assertRan(fn (PendingProcess $process): bool => in_array('--output-format', $process->command, true)
        && str_starts_with($process->path, storage_path('app/worktrees'))
        && $process->environment['GH_REPO'] === 'acme/app');
});

it('keeps the checkout to itself while it fetches the pull request, so review runners take turns', function () {
    GithubAccount::factory()->create(['token' => 'ghp_test']);
    connectClaude();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/app', ['local_path' => sys_get_temp_dir()]))->create(['number' => 7]);
    $run = ReviewRun::factory()->queued()->for($pullRequest)->create(['head_sha' => 'abc123']);
    $anotherRunnerCouldFetch = null;
    Process::fake([
        '*--output-format*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []])),
        '*--no-write-fetch-head*' => function () use (&$anotherRunnerCouldFetch) {
            $anotherRunnerCouldFetch = PullRequestCheckout::lock(sys_get_temp_dir())->get();

            return Process::result('');
        },
        '*rev-parse*refs/prism/pr-7*' => Process::result('abc123'),
        '*' => Process::result(''),
    ]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh()->status)->toBe(AiTaskStatus::Completed)
        ->and($anotherRunnerCouldFetch)->toBeFalse()
        ->and(PullRequestCheckout::lock(sys_get_temp_dir())->get())->toBeTrue();
});

it('reviews from the diff alone when GitHub has a different head than the one PRism synced', function () {
    GithubAccount::factory()->create(['token' => 'ghp_test']);
    connectClaude();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/app', ['local_path' => sys_get_temp_dir()]))->create(['number' => 7, 'head_sha' => 'abc123']);
    $run = ReviewRun::factory()->queued()->for($pullRequest)->create();
    Process::fake([
        '*rev-parse*refs/prism/pr-7*' => Process::result('def456'),
        '*--output-format*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []])),
        '*' => Process::result(''),
    ]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh()->status)->toBe(AiTaskStatus::Completed);
    Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('worktree', $process->command, true) && in_array('add', $process->command, true));
    Process::assertRan(fn (PendingProcess $process): bool => in_array('--output-format', $process->command, true)
        && $process->path === storage_path('app/claude-workspace'));
});

it('leaves time to prepare and remove the worktree around the longest review', function () {
    $job = new RunPullRequestReview(ReviewRun::factory()->queued()->make());

    expect(Git::PREPARE_WORKTREE_TIMEOUT + ClaudeCode::MINIMUM_TIMEOUT_SECONDS + Git::REMOVE_WORKTREE_TIMEOUT + RunPullRequestReview::SAVING_SECONDS)
        ->toBeLessThanOrEqual($job->timeout);
});

it('records whether the linked checkout could be used', function (?string $localPath, string $fetchedSha, bool $failed) {
    GithubAccount::factory()->create(['token' => 'ghp_test']);
    connectClaude();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/app', ['local_path' => $localPath]))->create(['number' => 7, 'head_sha' => 'abc123']);
    $run = ReviewRun::factory()->queued()->for($pullRequest)->create();
    Process::fake([
        '*rev-parse*refs/prism/pr-7*' => Process::result($fetchedSha),
        '*--output-format*' => Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []])),
        '*' => Process::result(''),
    ]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh())->status->toBe(AiTaskStatus::Completed)->checkout_failed->toBe($failed);
})->with([
    'used' => [sys_get_temp_dir(), 'abc123', false],
    'new commits were pushed while it waited' => [sys_get_temp_dir(), 'newersha', true],
    'none is linked' => [null, 'abc123', false],
]);

it('leaves a review cancelled just as Claude finished cancelled', function () {
    GithubAccount::factory()->create();
    connectClaude();
    $run = ReviewRun::factory()->queued()->create();
    Process::fake(['*' => function () use ($run) {
        ReviewRun::findOrFail($run->id)->cancel();

        return Process::result(claudeOutput(['summary' => 's', 'verdict' => 'approve', 'findings' => [], 'previous_findings' => []]));
    }]);

    RunPullRequestReview::dispatchSync($run);

    expect($run->fresh())->status->toBe(AiTaskStatus::Cancelled)->summary->toBeNull()
        ->and(Alert::count())->toBe(0);
});
