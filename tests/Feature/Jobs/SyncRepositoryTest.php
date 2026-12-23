<?php

use App\Actions\RefreshPullRequest;
use App\Enums\AiTaskStatus;
use App\Enums\AlertType;
use App\Enums\ClaudeAuthMode;
use App\Enums\ClaudeEffort;
use App\Jobs\RunPullRequestReview;
use App\Jobs\SyncRepository;
use App\Models\Alert;
use App\Models\GithubAccount;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Services\AppSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Browser\Support\FakeGithub;

it('starts an AI review when the user is newly asked to review and auto review is on', function () {
    Http::preventStrayRequests();
    Queue::fake([RunPullRequestReview::class]);
    GithubAccount::factory()->create(['login' => 'octocat']);
    $settings = app(AppSettings::class);
    $settings->set(AppSettings::AUTO_REVIEW_ON_REQUEST, true);
    $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $repository = Repository::factory()->create(['synced_at' => now()->subMinutes(5)]);
    $requested = ['reviewRequests' => ['nodes' => [['requestedReviewer' => ['__typename' => 'User', 'login' => 'octocat']]]]];
    Http::fake(['api.github.com/graphql' => Http::response(githubOpenPullRequestsResponse([
        githubPullRequestNode(['number' => 1, ...$requested]),
        githubPullRequestNode(['number' => 2, 'isDraft' => true, ...$requested]),
    ]))]);

    SyncRepository::dispatchSync($repository);

    expect(ReviewRun::sole())
        ->pullRequest->number->toBe(1)
        ->effort->toBe(ClaudeEffort::Medium)
        ->ultracode->toBeFalse();
    Queue::assertPushed(RunPullRequestReview::class, 1);
});

it('does not start AI reviews when auto review is off', function () {
    Http::preventStrayRequests();
    Queue::fake([RunPullRequestReview::class]);
    GithubAccount::factory()->create(['login' => 'octocat']);
    app(AppSettings::class)->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
    $repository = Repository::factory()->create();
    Http::fake(['api.github.com/graphql' => Http::response(githubOpenPullRequestsResponse([
        githubPullRequestNode(['reviewRequests' => ['nodes' => [['requestedReviewer' => ['__typename' => 'User', 'login' => 'octocat']]]]]),
    ]))]);

    SyncRepository::dispatchSync($repository);

    expect(ReviewRun::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('sends a desktop alert for a new pull request when that alert is switched on', function () {
    Http::preventStrayRequests();
    config(['nativephp-internal.running' => true]);
    GithubAccount::factory()->create(['login' => 'octocat']);
    app(AppSettings::class)->set('notifications.'.AlertType::NewPullRequests->value, true);
    $repository = Repository::factory()->create(['synced_at' => now()->subMinutes(5)]);
    Http::fake([
        'api.github.com/graphql' => Http::response(githubOpenPullRequestsResponse([githubPullRequestNode(['number' => 7, 'title' => 'Add dark mode'])])),
        '*/api/notification' => Http::response(['reference' => 'x']),
        '*/api/dock/*' => Http::response(),
    ]);

    SyncRepository::dispatchSync($repository);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/notification')
        && $request['title'] === 'New pull request'
        && str_contains($request['body'] ?? $request['message'] ?? '', 'Add dark mode'));
    $pullRequest = $repository->pullRequests()->sole();
    expect(Alert::sole())
        ->type->toBe(AlertType::NewPullRequests)
        ->pull_request_id->toBe($pullRequest->id)
        ->url->toBe("/pull-requests/{$pullRequest->id}");
});

describe('automatic AI reviews of one pull request over several syncs', function () {
    beforeEach(function () {
        Http::preventStrayRequests();
        Queue::fake([RunPullRequestReview::class]);
        $settings = app(AppSettings::class);
        $settings->set(AppSettings::AUTO_REVIEW_ON_REQUEST, true);
        $settings->set(AppSettings::CLAUDE_AUTH_MODE, ClaudeAuthMode::CliLogin->value);
        $this->account = GithubAccount::factory()->create(['login' => 'octocat']);
        $this->repository = Repository::factory()->create(['synced_at' => now()->subMinutes(5)]);
        $this->node = githubPullRequestNode();
        Http::fake(['api.github.com/graphql' => fn (Request $request) => Http::response(str_contains($request['query'], 'states: OPEN')
            ? githubOpenPullRequestsResponse([$this->node])
            : ['data' => ['repository' => ['pullRequest' => $this->node]]])]);
        // How many reviews were started by the time the pull request looks like this on GitHub.
        $this->reviewsAfter = function (array ...$fields): int {
            $this->node = githubPullRequestNode(array_merge(...$fields));
            SyncRepository::dispatchSync($this->repository->fresh());
            ReviewRun::query()->update(['status' => AiTaskStatus::Completed]);

            return ReviewRun::count();
        };
    });

    it('starts one when the user is asked again after GitHub dismissed their review', function () {
        $dismissed = FakeGithub::reviewedBy('octocat', 'DISMISSED');

        expect(($this->reviewsAfter)(FakeGithub::reviewedBy('octocat', 'APPROVED')))->toBe(0)
            ->and(($this->reviewsAfter)($dismissed))->toBe(0)
            ->and(($this->reviewsAfter)($dismissed, FakeGithub::requestedFrom('octocat', '2026-10-03T10:00:00Z')))->toBe(1);
    });

    it('starts one when the draft they were asked to review becomes ready', function () {
        $requested = FakeGithub::requestedFrom('octocat');

        expect(($this->reviewsAfter)($requested, ['isDraft' => true]))->toBe(0)
            ->and(($this->reviewsAfter)($requested))->toBe(1)
            ->and(($this->reviewsAfter)($requested))->toBe(1);
    });

    it('starts one when opening the pull request brought the request in before the sync', function () {
        $pullRequest = PullRequest::factory()->for($this->repository)->create(['number' => 1]);
        $this->node = githubPullRequestNode(FakeGithub::requestedFrom('octocat'));
        app(RefreshPullRequest::class)->handle($pullRequest, $this->account);
        expect($pullRequest->fresh()->is_review_requested_from_me)->toBeTrue();

        expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1);
    });

    it('starts no second one when a team is asked as well while the user is still being asked', function () {
        $this->account->update(['teams' => [['organization' => 'acme', 'slug' => 'reviewers', 'name' => 'Reviewers']]]);
        $byName = FakeGithub::requestedFrom('octocat');
        $byTeam = FakeGithub::requestedFromTeam('acme', 'reviewers', '2026-10-03T10:00:00Z');

        expect(($this->reviewsAfter)($byName))->toBe(1)
            ->and(($this->reviewsAfter)(array_merge_recursive($byName, $byTeam)))->toBe(1);
    });

    it('starts another when the user reviewed and is asked again', function () {
        expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1)
            ->and(($this->reviewsAfter)(FakeGithub::reviewedBy('octocat', 'CHANGES_REQUESTED'), FakeGithub::onceRequestedFrom('octocat')))->toBe(1)
            ->and(($this->reviewsAfter)(FakeGithub::reviewedBy('octocat', 'CHANGES_REQUESTED'), FakeGithub::requestedFrom('octocat', '2026-10-03T10:00:00Z')))->toBe(2);
    });

    it('starts another when the user reviewed and was asked again since the last sync', function () {
        expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1)
            ->and(($this->reviewsAfter)(FakeGithub::reviewedBy('octocat', 'CHANGES_REQUESTED'), FakeGithub::requestedFrom('octocat', '2026-10-03T10:00:00Z')))->toBe(2);
    });

    it('starts no second one when the user approves while a sync is still reading what was there before', function () {
        expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1);
        $this->node = githubPullRequestNode([...FakeGithub::reviewedBy('octocat', 'APPROVED'), ...FakeGithub::onceRequestedFrom('octocat')]);
        app(RefreshPullRequest::class)->handle(PullRequest::sole(), $this->account);
        expect(PullRequest::sole()->is_review_requested_from_me)->toBeFalse();

        expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1);
    });

    describe('when so many others were asked after the user that GitHub does not say when the user was', function () {
        beforeEach(function () {
            $this->requestedBeforeOthers = [
                'reviewRequests' => FakeGithub::requestedFrom('octocat')['reviewRequests'],
                'reviewRequestedEvents' => ['nodes' => array_map(
                    fn (int $number): array => FakeGithub::requestedFrom("reviewer-{$number}", '2026-10-03T10:00:00Z')['reviewRequestedEvents']['nodes'][0],
                    range(1, 20),
                )],
            ];
        });

        it('starts another when the user reviewed in the meantime', function (string $state, bool $keepsAwaiting) {
            app(AppSettings::class)->set(AppSettings::KEEP_AWAITING_AFTER_COMMENTS, $keepsAwaiting);
            $reviewed = FakeGithub::reviewedBy('octocat', $state, at: '2026-10-03T09:00:00Z');

            expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1)
                ->and(($this->reviewsAfter)($reviewed, $this->requestedBeforeOthers))->toBe(2)
                ->and(($this->reviewsAfter)($reviewed, $this->requestedBeforeOthers))->toBe(2);
        })->with([
            'asking for changes' => ['CHANGES_REQUESTED', false],
            'with a comment, which keeps the pull request awaiting' => ['COMMENTED', true],
        ]);

        it('starts no second one when the user was still being asked', function () {
            expect(($this->reviewsAfter)(FakeGithub::requestedFrom('octocat')))->toBe(1)
                ->and(($this->reviewsAfter)($this->requestedBeforeOthers))->toBe(1);
        });
    });

    it('starts no second one for a request that is too old for GitHub to say when it was made', function () {
        $requested = ['reviewRequests' => FakeGithub::requestedFrom('octocat')['reviewRequests']];

        expect(($this->reviewsAfter)($requested))->toBe(1)
            ->and(($this->reviewsAfter)($requested))->toBe(1);
    });
});

it('does not take review requests that were open before PRism remembered them for new ones', function () {
    $awaiting = PullRequest::factory()->awaitingMyReview()->create(['github_updated_at' => '2026-12-01 10:00:00']);
    $draft = PullRequest::factory()->awaitingMyReview()->create(['is_draft' => true]);
    Schema::table('pull_requests', fn (Blueprint $table) => $table->dropColumn('review_requests_handled_until'));

    (require database_path('migrations/2026_12_22_123403_add_review_requests_handled_until_to_pull_requests_table.php'))->up();

    expect($awaiting->fresh()->review_requests_handled_until?->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and($draft->fresh()->review_requests_handled_until)->toBeNull();
});
