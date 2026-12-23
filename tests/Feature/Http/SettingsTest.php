<?php

use App\Enums\AlertType;
use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Enums\NotificationSound;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\SyncGithub;
use App\Models\Setting;
use App\Services\AppSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;
use Native\Desktop\DataObjects\QueueConfig;
use Native\Desktop\Facades\QueueWorker;

it('saves an Anthropic API key encrypted', function () {
    onboardedAccount();

    $response = $this->put(route('settings.claude.update'), [
        'auth_mode' => 'api_key',
        'credential' => 'sk-ant-secret',
        'model' => 'sonnet',
        'max_budget_usd' => '2.50',
    ]);

    $response->assertSessionHasNoErrors()->assertSessionHas('success', 'Claude settings saved.');
    $settings = app(AppSettings::class);
    expect($settings->claudeAuthMode())->toBe(ClaudeAuthMode::ApiKey)
        ->and($settings->claudeCredential())->toBe('sk-ant-secret')
        ->and($settings->claudeModel())->toBe('sonnet')
        ->and($settings->claudeMaxBudgetUsd())->toBe(2.5)
        ->and(Setting::where('key', AppSettings::CLAUDE_CREDENTIAL)->value('value'))->not->toContain('sk-ant-secret');
});

it('has Claude work at medium effort until the user chooses another level', function () {
    onboardedAccount();
    $effortOnThePage = fn (string $effort): Closure => fn (Assert $page) => $page
        ->where('settings.effort', $effort)
        ->where('claude.effort', $effort);

    $this->get(route('settings.claude'))->assertInertia($effortOnThePage('medium'));

    $this->put(route('settings.claude.update'), ['auth_mode' => 'cli_login', 'effort' => 'xhigh'])->assertSessionHasNoErrors();

    expect(app(AppSettings::class)->claudeEffort())->toBe(ClaudeEffort::ExtraHigh);
    $this->get(route('settings.claude'))->assertInertia($effortOnThePage('xhigh'));
});

it('refuses an effort Claude Code does not have', function () {
    onboardedAccount();

    $this->put(route('settings.claude.update'), ['auth_mode' => 'cli_login', 'effort' => 'ultracode'])->assertSessionHasErrors('effort');

    expect(app(AppSettings::class)->claudeEffort())->toBe(ClaudeEffort::Medium);
});

it('requires a key when switching to API key authentication', function () {
    onboardedAccount();

    $response = $this->put(route('settings.claude.update'), ['auth_mode' => 'api_key']);

    $response->assertSessionHasErrors(['credential' => 'Paste your API key or token.']);
    expect(app(AppSettings::class)->isClaudeConfigured())->toBeFalse();
});

it('keeps the saved key when the mode is unchanged and the key field is left blank', function () {
    onboardedAccount();
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::ApiKey->value);
    $settings->setSecret(AppSettings::CLAUDE_CREDENTIAL, 'sk-ant-old');

    $this->put(route('settings.claude.update'), ['auth_mode' => 'api_key', 'credential' => null]);

    expect(app(AppSettings::class)->claudeCredential())->toBe('sk-ant-old');
});

it('forgets the saved key when switching to the Claude Code login', function () {
    onboardedAccount();
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::ApiKey->value);
    $settings->setSecret(AppSettings::CLAUDE_CREDENTIAL, 'sk-ant-old');

    $this->put(route('settings.claude.update'), ['auth_mode' => 'cli_login']);

    expect(app(AppSettings::class)->claudeCredential())->toBeNull()
        ->and(app(AppSettings::class)->claudeAuthMode())->toBe(ClaudeAuthMode::CliLogin);
});

it('saves the review prompt and what the app may write to GitHub', function () {
    onboardedAccount();

    $response = $this->put(route('settings.review.update'), [
        'prompt' => 'You are a lead developer reviewing PR #{number}.',
        'allow_posting_findings' => true,
        'allow_replying_to_comments' => false,
        'auto_review_on_request' => true,
    ]);

    $response->assertSessionHas('success', 'Review settings saved.');
    $settings = app(AppSettings::class);
    expect($settings->reviewPrompt())->toBe('You are a lead developer reviewing PR #{number}.')
        ->and($settings->allowsPostingFindings())->toBeTrue()
        ->and($settings->allowsReplyingToComments())->toBeFalse()
        ->and($settings->reviewsAutomaticallyWhenRequested())->toBeTrue();
});

it('syncs with GitHub when the user changes whether comments end a review request', function () {
    onboardedAccount();
    Bus::fake();
    $settings = [
        'prompt' => AppSettings::DEFAULT_REVIEW_PROMPT,
        'allow_posting_findings' => false,
        'allow_replying_to_comments' => false,
        'auto_review_on_request' => false,
        'keep_awaiting_after_comments' => true,
    ];

    $this->put(route('settings.review.update'), $settings)->assertSessionHas('success', 'Review settings saved.');

    expect(app(AppSettings::class)->keepsAwaitingAfterComments())->toBeTrue();
    Bus::assertDispatchedTimes(SyncGithub::class, 1);

    $this->put(route('settings.review.update'), $settings);

    Bus::assertDispatchedTimes(SyncGithub::class, 1);
});

it('saves whether pull requests a teammate reviewed for the user\'s team stay on My pull requests', function () {
    onboardedAccount();

    $response = $this->put(route('settings.review.update'), [
        'prompt' => AppSettings::DEFAULT_REVIEW_PROMPT,
        'allow_posting_findings' => false,
        'allow_replying_to_comments' => false,
        'auto_review_on_request' => false,
        'keep_answered_team_requests' => true,
    ]);

    $response->assertSessionHas('success', 'Review settings saved.');
    expect(app(AppSettings::class)->keepsAnsweredTeamRequests())->toBeTrue();
});

it('runs two reviews at once until the user chooses how many, and starts more runners straight away', function () {
    onboardedAccount();
    config(['nativephp-internal.running' => true]);
    $queueWorkers = QueueWorker::fake();
    expect(app(AppSettings::class)->reviewRunners())->toBe(2);

    $response = $this->put(route('settings.review.update'), [
        'prompt' => AppSettings::DEFAULT_REVIEW_PROMPT,
        'allow_posting_findings' => false,
        'allow_replying_to_comments' => false,
        'auto_review_on_request' => false,
        'review_runners' => 4,
    ]);

    $response->assertSessionHas('success', 'Review settings saved.');
    expect(app(AppSettings::class)->reviewRunners())->toBe(4)
        ->and(collect($queueWorkers->ups)->map(fn (QueueConfig $config): string => $config->alias)->all())->toBe(['reviews-2', 'reviews-3', 'reviews-4']);
});

it('runs between one and four reviews at once', function (int $runners) {
    onboardedAccount();

    $response = $this->put(route('settings.review.update'), [
        'prompt' => AppSettings::DEFAULT_REVIEW_PROMPT,
        'allow_posting_findings' => false,
        'allow_replying_to_comments' => false,
        'auto_review_on_request' => false,
        'review_runners' => $runners,
    ]);

    $response->assertSessionHasErrors('review_runners');
    expect(app(AppSettings::class)->reviewRunners())->toBe(2);
})->with([0, 5]);

it('saves which desktop alerts the user wants', function () {
    onboardedAccount();

    $response = $this->put(route('settings.notifications.update'), [
        'desktop' => true,
        'follow_up_activity' => false,
        'review_requests' => true,
        'mentions' => false,
        'my_pull_requests' => true,
        'commented' => false,
        'ci' => false,
        'new_pull_requests' => true,
        'review_finished' => true,
        'sound' => 'submarine',
    ]);

    $response->assertSessionHas('success', 'Notification settings saved.');
    $settings = app(AppSettings::class);
    expect($settings->wantsAlert(AlertType::NewPullRequests))->toBeTrue()
        ->and($settings->wantsAlert(AlertType::Mentions))->toBeFalse()
        ->and($settings->alertsOnFollowUpActivity())->toBeFalse()
        ->and($settings->notificationSound())->toBe(NotificationSound::Submarine);
});

it('rejects a notification sound that does not exist', function () {
    onboardedAccount();

    $response = $this->put(route('settings.notifications.update'), [
        'desktop' => true,
        'follow_up_activity' => false,
        ...collect(AlertType::cases())->mapWithKeys(fn (AlertType $type): array => [$type->value => true])->all(),
        'sound' => 'airhorn',
    ]);

    $response->assertSessionHasErrors('sound');
    expect(app(AppSettings::class)->get(AppSettings::NOTIFY_SOUND))->toBeNull();
});

it('plays the sound picked on the page in a test notification before it is saved', function () {
    onboardedAccount();
    config(['nativephp-internal.running' => true]);
    Http::fake(['*/api/notification' => Http::response(['reference' => 'x'])]);
    app(AppSettings::class)->set(AppSettings::NOTIFY_SOUND, NotificationSound::Glass->value);

    $response = $this->post(route('settings.notifications.test'), ['sound' => 'hero']);

    $response->assertSessionHas('success', 'Test notification sent.');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification') && $request['sound'] === 'Hero');
});

it('does not run Claude Code when the page only refreshes its sidebar', function () {
    onboardedAccount();
    Process::fake();

    $this->get(route('settings.claude'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'settings/Claude',
        'X-Inertia-Partial-Data' => 'counts',
    ])->assertOk();

    Process::assertNothingRan();
});
