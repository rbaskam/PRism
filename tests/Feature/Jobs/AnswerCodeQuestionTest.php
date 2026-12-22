<?php

use App\Enums\AiTaskStatus;
use App\Enums\ClaudeAuthMode;
use App\Jobs\AnswerCodeQuestion;
use App\Models\Alert;
use App\Models\CodeQuestion;
use App\Models\GithubAccount;
use App\Services\AppSettings;
use App\Services\Claude\ClaudeCode;
use App\Services\Claude\ClaudeException;
use App\Services\Git\Git;
use Illuminate\Process\PendingProcess;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    GithubAccount::factory()->create(['login' => 'octocat']);
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    app(AppSettings::class)->set(AppSettings::CLAUDE_BINARY_PATH, PHP_BINARY);
});

it('stores Claude\'s answer and suggested rewrite', function () {
    $question = CodeQuestion::factory()->queued()->create();
    Process::fake(['*' => Process::result(json_encode([
        'type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => '',
        'structured_output' => ['answer' => 'Use `sum()`.', 'suggested_code' => '$total = collect($items)->sum(\'price\');'],
        'total_cost_usd' => 0.01, 'duration_ms' => 9000,
    ]))]);

    AnswerCodeQuestion::dispatchSync($question);

    expect($question->fresh())
        ->status->toBe(AiTaskStatus::Completed)
        ->answer->toBe('Use `sum()`.')
        ->suggested_code->toBe('$total = collect($items)->sum(\'price\');')
        ->duration_ms->toBe(9000);
    Process::assertRan(fn (PendingProcess $process): bool => str_contains($process->input, $question->selected_code)
        && str_contains($process->input, 'Their question: Is there a better way to write this?'));
});

it('includes the earlier questions and answers when asking a follow-up', function () {
    $root = CodeQuestion::factory()->create(['prompt' => 'What does this do?', 'answer' => 'It sums prices.']);
    $followUp = CodeQuestion::factory()->queued()->create(['pull_request_id' => $root->pull_request_id, 'parent_id' => $root->id, 'prompt' => 'Is it slow?']);
    Process::fake(['*' => Process::result(json_encode([
        'type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => '',
        'structured_output' => ['answer' => 'No.', 'suggested_code' => null],
    ]))]);

    AnswerCodeQuestion::dispatchSync($followUp);

    Process::assertRan(fn (PendingProcess $process): bool => str_contains($process->input, "Q: What does this do?\nA: It sums prices.")
        && str_contains($process->input, 'Their question: Is it slow?'));
});

it('leaves time to prepare and remove the worktree around the longest answer', function () {
    $job = new AnswerCodeQuestion(CodeQuestion::factory()->queued()->make());

    expect(Git::PREPARE_WORKTREE_TIMEOUT + ClaudeCode::MINIMUM_TIMEOUT_SECONDS + Git::REMOVE_WORKTREE_TIMEOUT + AnswerCodeQuestion::SAVING_SECONDS)
        ->toBeLessThanOrEqual($job->timeout);
});

it('stops Claude when the user deletes the question', function () {
    $question = CodeQuestion::factory()->queued()->create();
    Process::fake(['*' => Process::describe()->output('{}')->iterations(ClaudeCode::POLLS_PER_CHECK * 3)]);
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => CodeQuestion::query()->whereKey($question->id)->delete());

    AnswerCodeQuestion::dispatchSync($question);

    Sleep::assertSleptTimes(ClaudeCode::POLLS_PER_CHECK);
    expect(Alert::count())->toBe(0);
});

it('says when Claude could not answer, in words that mean something', function (?Throwable $exception, string $error) {
    $question = CodeQuestion::factory()->queued()->create();

    (new AnswerCodeQuestion($question))->failed($exception);

    expect($question->fresh())
        ->status->toBe(AiTaskStatus::Failed)
        ->error->toBe($error)
        ->and(Alert::sole()->title)->toBe("Claude couldn't answer your question");
})->with([
    'Claude says why' => [new ClaudeException('Usage limit reached.'), 'Usage limit reached.'],
    'PRism was closed' => [new MaxAttemptsExceededException('App\Jobs\AnswerCodeQuestion has been attempted too many times.'), 'PRism was closed (or stopped responding) before Claude finished.'],
    'it took too long' => [new TimeoutExceededException('App\Jobs\AnswerCodeQuestion has timed out.'), 'Claude ran out of time before it finished.'],
    'no reason' => [null, 'Claude stopped unexpectedly.'],
]);

it('keeps what a question cost when Claude could not answer it', function (array $result) {
    $question = CodeQuestion::factory()->queued()->create();
    Process::fake(['*' => Process::result(json_encode(['type' => 'result', 'total_cost_usd' => 0.75, 'duration_ms' => 6000, ...$result]))]);

    expect(fn () => AnswerCodeQuestion::dispatchSync($question))->toThrow(ClaudeException::class);

    expect($question->fresh())
        ->status->toBe(AiTaskStatus::Failed)
        ->cost_usd->toBe(0.75)
        ->duration_ms->toBe(6000);
})->with([
    'stopped by an error' => [['subtype' => 'error_max_budget_usd', 'is_error' => true, 'errors' => []]],
    'finished without an answer' => [['subtype' => 'success', 'is_error' => false, 'result' => 'No idea.']],
]);

it('keeps the answer when the queue gives up on a question that was already answered', function () {
    $question = CodeQuestion::factory()->create(['answer' => 'It sums prices.']);

    (new AnswerCodeQuestion($question))->failed(new MaxAttemptsExceededException('Attempted too many times.'));

    expect($question->fresh())
        ->status->toBe(AiTaskStatus::Completed)
        ->error->toBeNull()
        ->and(Alert::count())->toBe(0);
});
