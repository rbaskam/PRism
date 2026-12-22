<?php

use App\Actions\PollGithubNotifications;
use App\Enums\AlertType;
use App\Jobs\SyncRepository;
use App\Models\Alert;
use App\Models\GithubAccount;
use App\Models\GithubNotification;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\AppSettings;
use App\Services\Github\GithubClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * @return array<string, mixed>
 */
function githubNotificationThread(string $id, string $reason, int $number = 12, string $updatedAt = '2026-10-13T09:00:00Z'): array
{
    return [
        'id' => $id,
        'reason' => $reason,
        'unread' => true,
        'updated_at' => $updatedAt,
        'subject' => [
            'title' => 'Add rate limiting',
            'url' => "https://api.github.com/repos/acme/app/pulls/{$number}",
            'type' => 'PullRequest',
        ],
        'repository' => ['full_name' => 'acme/app', 'html_url' => 'https://github.com/acme/app'],
    ];
}

beforeEach(function () {
    Http::preventStrayRequests();
    config(['nativephp-internal.running' => true]);
});

it('sends a desktop notification when a review is requested', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    $repository = Repository::factory()->create(['full_name' => 'acme/app']);
    $pullRequest = PullRequest::factory()->for($repository)->create(['number' => 12]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'review_requested')], 200, ['Last-Modified' => 'Tue, 13 Oct 2026 09:00:00 GMT']),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    $notification = GithubNotification::sole();
    expect($notification)
        ->pull_request_id->toBe($pullRequest->id)
        ->html_url->toBe('https://github.com/acme/app/pull/12')
        ->desktop_notified_at->not->toBeNull();
    expect($account->fresh()->notifications_last_modified)->toBe('Tue, 13 Oct 2026 09:00:00 GMT');
    $alert = Alert::sole();
    expect($alert)
        ->type->toBe(AlertType::ReviewRequests)
        ->pull_request_id->toBe($pullRequest->id)
        ->url->toBe("/pull-requests/{$pullRequest->id}");
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'Review requested'
        && $request['reference'] === "alert:{$alert->id}");
    Queue::assertPushed(SyncRepository::class, fn (SyncRepository $job): bool => $job->repository->is($repository));
});

it('does not alert about old notifications on the first poll', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => null]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'mention')]),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(GithubNotification::sole()->desktop_notified_at)->not->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('does not alert about mentions when mention alerts are turned off', function () {
    app(AppSettings::class)->set('notifications.'.AlertType::Mentions->value, false);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'team_mention')]),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('does not alert twice about the same notification', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    GithubNotification::factory()->create([
        'github_id' => '100',
        'reason' => 'mention',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:30',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'mention')]),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('does nothing when GitHub reports no new notifications since the last poll', function () {
    $account = GithubAccount::factory()->create([
        'notifications_polled_at' => now()->subMinute(),
        'notifications_last_modified' => 'Tue, 13 Oct 2026 09:00:00 GMT',
    ]);
    Http::fake(['api.github.com/notifications*' => Http::response(null, 304)]);

    app(PollGithubNotifications::class)->handle($account);

    expect(GithubNotification::count())->toBe(0)
        ->and($account->fresh()->notifications_last_modified)->toBe('Tue, 13 Oct 2026 09:00:00 GMT');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('If-Modified-Since', 'Tue, 13 Oct 2026 09:00:00 GMT'));
});

it('alerts about a review request once, not on every later update to the pull request', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    GithubNotification::factory()->create([
        'github_id' => '100',
        'reason' => 'review_requested',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:30',
    ]);
    Http::fake(['api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'review_requested', updatedAt: '2026-10-13T10:00:00Z')])]);

    app(PollGithubNotifications::class)->handle($account);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('alerts about later activity on a review request when the user asks for it', function () {
    Queue::fake([SyncRepository::class]);
    app(AppSettings::class)->set(AppSettings::NOTIFY_FOLLOW_UP_ACTIVITY, true);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    GithubNotification::factory()->create([
        'github_id' => '100',
        'reason' => 'review_requested',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:30',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'review_requested', updatedAt: '2026-10-13T10:00:00Z')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('alerts about each new comment on the user\'s own pull request', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    GithubNotification::factory()->create([
        'github_id' => '200',
        'reason' => 'author',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:30',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('200', 'author', updatedAt: '2026-10-13T10:00:00Z')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'New activity on your pull request');
});

it('does not alert about CI results unless switched on', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    Http::fake(['api.github.com/notifications*' => Http::response([githubNotificationThread('300', 'ci_activity')])]);

    app(PollGithubNotifications::class)->handle($account);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('closes a pull request merged on GitHub as soon as its notification updates, without waiting for the next full sync', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    $repository = trackedRepository('acme/app');
    $pullRequest = PullRequest::factory()->for($repository)->awaitingMyReview()->create(['number' => 12]);
    GithubNotification::factory()->create([
        'github_id' => '100',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:00',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'review_requested', 12, '2026-10-14T09:00:00Z')]),
        'api.github.com/graphql' => Http::sequence()
            ->push(githubOpenPullRequestsResponse([]))
            ->push(['data' => ['nodes' => [
                ['id' => $pullRequest->node_id, 'state' => 'MERGED', 'closedAt' => '2026-10-14T09:00:00Z', 'mergedAt' => '2026-10-14T09:00:00Z'],
            ]]]),
        '*/api/*' => Http::response(),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect($pullRequest->fresh())
        ->state->toBe(PullRequest::STATE_CLOSED)
        ->closed_at->not->toBeNull()
        ->merged_at->not->toBeNull();
});

it('leaves repositories alone when nothing changed on their pull requests', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    trackedRepository('acme/app');
    GithubNotification::factory()->create(['github_id' => '100', 'github_updated_at' => '2026-10-13 09:00:00']);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'review_requested', 12, '2026-10-13T09:00:00Z')]),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    Queue::assertNotPushed(SyncRepository::class);
});

it('does not sync a repository for activity on its issues', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    trackedRepository('acme/app');
    $issue = githubNotificationThread('200', 'mention');
    $issue['subject'] = ['title' => 'Login page is slow', 'url' => 'https://api.github.com/repos/acme/app/issues/7', 'type' => 'Issue'];
    Http::fake([
        'api.github.com/notifications*' => Http::response([$issue]),
        '*/api/*' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    Queue::assertNotPushed(SyncRepository::class);
});

it('opens alerts about comments on the pull request\'s conversation', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    $repository = trackedRepository('acme/app');
    $pullRequest = PullRequest::factory()->for($repository)->authoredByMe()->create(['number' => 12]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('300', 'author')]),
        '*/api/*' => Http::response(['reference' => 'x']),
        'api.github.com/graphql' => Http::response(githubOpenPullRequestsResponse([])),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(Alert::sole()->url)->toBe("/pull-requests/{$pullRequest->id}?tab=conversation");
});

it('opens an alert about a pull request that has not synced yet through the inbox, which fetches it', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('500', 'review_requested')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    $notification = GithubNotification::sole();
    expect(Alert::sole())
        ->pull_request_id->toBeNull()
        ->url->toBe("/inbox/{$notification->id}/open");
});

it('opens an alert about an issue on github.com', function () {
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    $issue = githubNotificationThread('600', 'mention');
    $issue['subject'] = ['title' => 'Login page is slow', 'url' => 'https://api.github.com/repos/acme/app/issues/7', 'type' => 'Issue'];
    Http::fake([
        'api.github.com/notifications*' => Http::response([$issue]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(Alert::sole()->url)->toBe('https://github.com/acme/app/issues/7');
});

it('keeps alerts for the bell when desktop notifications are off', function () {
    app(AppSettings::class)->set(AppSettings::NOTIFY_DESKTOP, false);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('400', 'mention')]),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(Alert::sole()->title)->toBe('You were mentioned');
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification'));
});

it('alerts about a review request on a pull request that had another notification before', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    GithubNotification::factory()->create([
        'github_id' => '100',
        'reason' => 'comment',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:00',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'review_requested', updatedAt: '2026-10-13T10:00:00Z')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(Alert::sole()->title)->toBe('Review requested');
});

it('keeps alerting about activity on the user\'s own pull request after they were mentioned on it', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    PullRequest::factory()->for(trackedRepository('acme/app'))->authoredByMe()->create(['number' => 12]);
    GithubNotification::factory()->create([
        'github_id' => '100',
        'reason' => 'mention',
        'github_updated_at' => '2026-10-13 09:00:00',
        'desktop_notified_at' => '2026-10-13 09:00:00',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'mention', updatedAt: '2026-10-13T10:00:00Z')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(Alert::sole())
        ->type->toBe(AlertType::MyPullRequests)
        ->title->toBe('New activity on your pull request');
});

it('alerts about a second comment soon after the first when this computer\'s clock runs fast', function () {
    Queue::fake([SyncRepository::class]);
    $this->travelTo('2026-10-13 09:05:00');
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    Http::fake([
        'api.github.com/notifications*' => Http::sequence()
            ->push([githubNotificationThread('200', 'author', updatedAt: '2026-10-13T09:00:00Z')])
            ->push([githubNotificationThread('200', 'author', updatedAt: '2026-10-13T09:01:00Z')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);
    app(PollGithubNotifications::class)->handle($account);

    expect(Alert::count())->toBe(2);
});

it('reads every page of notifications after a while away', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subDays(3)]);
    $firstPage = array_map(fn (int $number): array => githubNotificationThread((string) $number, 'subscribed', $number), range(1, GithubClient::NOTIFICATIONS_PER_PAGE));
    Http::fake([
        'api.github.com/notifications*' => Http::sequence()->push($firstPage)->push([githubNotificationThread('900', 'review_requested', 900)]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    expect(GithubNotification::count())->toBe(51)
        ->and(Alert::sole()->title)->toBe('Review requested');
});

it('lists the alerts from one check newest first', function () {
    Queue::fake([SyncRepository::class]);
    $account = onboardedAccount(['notifications_polled_at' => now()->subDays(2)]);
    Http::fake([
        // GitHub sends the newest first.
        'api.github.com/notifications*' => Http::response([
            githubNotificationThread('3', 'review_requested', 3, '2026-10-13T11:00:00Z'),
            githubNotificationThread('2', 'mention', 2, '2026-10-13T10:00:00Z'),
            githubNotificationThread('1', 'review_requested', 1, '2026-10-13T09:00:00Z'),
        ]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);

    app(PollGithubNotifications::class)->handle($account);

    $openedByAlert = collect($this->getJson(route('alerts.index'))->json('alerts'))->pluck('url');
    expect($openedByAlert->all())->toBe(GithubNotification::query()->latest('github_updated_at')->get()
        ->map(fn (GithubNotification $notification): string => route('inbox.open', $notification, absolute: false))->all());
});

it('has the conversation read again when something new happened on a pull request that no longer syncs', function () {
    Queue::fake([SyncRepository::class]);
    $account = GithubAccount::factory()->create(['notifications_polled_at' => now()->subMinute()]);
    $merged = PullRequest::factory()->for(trackedRepository('acme/app'))->closed()->create([
        'number' => 12,
        'github_updated_at' => '2026-10-13 08:00:00',
        'conversation' => ['threads' => [], 'comments' => [], 'reviews' => []],
        'conversation_synced_at' => '2026-10-13 08:00:00',
    ]);
    Http::fake([
        'api.github.com/notifications*' => Http::response([githubNotificationThread('100', 'mention', updatedAt: '2026-10-13T12:00:00Z')]),
        '*/api/notification' => Http::response(['reference' => 'x']),
    ]);
    expect($merged->hasCurrentConversation())->toBeTrue();

    app(PollGithubNotifications::class)->handle($account);

    expect($merged->fresh()->hasCurrentConversation())->toBeFalse();
    // Read again since: the same notification, seen once more, doesn't make it out of date.
    $merged->fresh()->update(['github_updated_at' => '2026-10-13 11:59:58', 'conversation_synced_at' => '2026-10-13 11:59:58']);
    app(PollGithubNotifications::class)->handle($account);
    expect($merged->fresh()->hasCurrentConversation())->toBeTrue();
});
