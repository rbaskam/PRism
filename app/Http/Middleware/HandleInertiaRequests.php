<?php

namespace App\Http\Middleware;

use App\Models\Alert;
use App\Models\GithubAccount;
use App\Models\GithubNotification;
use App\Models\PullRequest;
use App\Services\AppLock;
use App\Services\AppSettings;
use App\Services\Changelog;
use App\Services\ClaudeActivity;
use App\Services\UpdateChecker;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Inertia\Support\Header;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        if ($this->isRequestWithoutFlash($request)) {
            // A request that doesn't render flash messages must not use them up before the page that will.
            $request->session()->reflash();
        }

        $shared = [
            ...parent::share($request),
            'name' => config('app.name'),
            'isNative' => (bool) config('nativephp-internal.running'),
            // The installed desktop app shows a friendly message, with a restart button, when its server stops
            // answering properly; while developing, Laravel's error pages are more useful.
            'recoversFromServerProblems' => config('nativephp-internal.running') && ! config('app.debug'),
            'isContainer' => (bool) config('prism.running_in_container'),
            'appLock' => fn (): array => ['enabled' => app(AppSettings::class)->isAppLockEnabled()],
            'flash' => fn (): array => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ];

        // The lock screen gets nothing about the user's account or pull requests.
        if (app(AppLock::class)->isLocked($request->session())) {
            return $shared;
        }

        return [
            ...$shared,
            'github' => fn (): ?array => $this->github(),
            'claude' => fn (): array => $this->claude(app(AppSettings::class)),
            'appVersion' => fn (): string => app(UpdateChecker::class)->currentVersion(),
            'update' => fn (): ?array => app(UpdateChecker::class)->updateIsAvailable() ? app(UpdateChecker::class)->latestRelease() : null,
            'updateReady' => fn (): ?string => app(UpdateChecker::class)->readyVersion(),
            'whatsNew' => fn (): ?array => $this->whatsNew(),
            'counts' => fn (): array => $this->counts(),
            'claudeActivity' => fn (): array => app(ClaudeActivity::class)->summary(),
            'recentPullRequests' => fn (): array => $this->recentPullRequests(),
            'recentlyAddedPullRequests' => fn (): array => $this->recentlyAddedPullRequests(),
        ];
    }

    /**
     * Whether Claude can review, and what a review starts with unless the user picks something else in its dialog.
     *
     * @return array{configured: bool, effort: string, max_budget_usd: float|null}
     */
    private function claude(AppSettings $settings): array
    {
        return [
            'configured' => $settings->isClaudeConfigured(),
            'effort' => $settings->claudeEffort()->value,
            'max_budget_usd' => $settings->claudeMaxBudgetUsd(),
        ];
    }

    /**
     * The connected account, and whether GitHub stopped accepting its token.
     *
     * @return array{login: string, name: string|null, avatar_url: string|null, needs_reconnect: bool}|null
     */
    private function github(): ?array
    {
        $account = GithubAccount::current();

        return $account === null ? null : [
            'login' => $account->login,
            'name' => $account->name,
            'avatar_url' => $account->avatar_url,
            'needs_reconnect' => $account->token_rejected_at !== null,
        ];
    }

    /**
     * Sidebar badges.
     *
     * @return array{awaiting_review: int, unread_inbox: int, unread_alerts: int}
     */
    private function counts(): array
    {
        return [
            'awaiting_review' => PullRequest::query()->awaitingMyReview()->count(),
            'unread_inbox' => GithubNotification::unreadCount(),
            'unread_alerts' => Alert::query()->unread()->count(),
        ];
    }

    /**
     * The pull requests the user opened most recently, for the sidebar's "Recently viewed" list.
     *
     * @return list<array{id: int, reference: string, number: int, repository: string, title: string, state: string, is_draft: bool, merged_at: string|null, has_unseen_findings: bool, added_at: string|null}>
     */
    private function recentPullRequests(): array
    {
        return PullRequest::query()
            ->withoutCachedContent()
            ->recentlyViewed()
            ->with('repository')
            ->limit(PullRequest::RECENTLY_VIEWED_LIMIT)
            ->get()
            ->map($this->sidebarPullRequest(...))
            ->values()
            ->all();
    }

    /**
     * The pull requests that came to involve the user most recently, for the sidebar's "Recently added" list.
     *
     * @return list<array{id: int, reference: string, number: int, repository: string, title: string, state: string, is_draft: bool, merged_at: string|null, has_unseen_findings: bool, added_at: string|null}>
     */
    private function recentlyAddedPullRequests(): array
    {
        return PullRequest::query()
            ->withoutCachedContent()
            ->recentlyAdded(withAnsweredTeamRequests: app(AppSettings::class)->keepsAnsweredTeamRequests())
            ->with('repository')
            ->limit(PullRequest::RECENTLY_ADDED_LIMIT)
            ->get()
            ->map($this->sidebarPullRequest(...))
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, reference: string, number: int, repository: string, title: string, state: string, is_draft: bool, merged_at: string|null, has_unseen_findings: bool, added_at: string|null}
     */
    private function sidebarPullRequest(PullRequest $pullRequest): array
    {
        return [
            'id' => $pullRequest->id,
            'reference' => $pullRequest->reference(),
            'number' => $pullRequest->number,
            'repository' => $pullRequest->repository->name,
            'title' => $pullRequest->title,
            'state' => $pullRequest->state,
            'is_draft' => $pullRequest->is_draft,
            'merged_at' => $pullRequest->merged_at?->toIso8601String(),
            'has_unseen_findings' => $pullRequest->hasUnseenFindings(),
            'added_at' => $pullRequest->addedAt()?->toIso8601String(),
        ];
    }

    /**
     * The changelog for the version the user just updated to, until they dismiss it.
     *
     * @return array{version: string, notes: string}|null
     */
    private function whatsNew(): ?array
    {
        $version = app(UpdateChecker::class)->unseenVersion();
        $notes = $version === null ? null : app(Changelog::class)->notesFor($version);

        return filled($notes) ? ['version' => $version, 'notes' => $notes] : null;
    }

    /**
     * Whether the answer leaves flash messages and validation errors out: a poll or deferred load of other props, or
     * one of the page's own JSON requests, such as the one that says the user is still there.
     */
    private function isRequestWithoutFlash(Request $request): bool
    {
        if ($request->expectsJson() && ! $request->header(Header::INERTIA)) {
            return true;
        }

        $only = array_filter(explode(',', (string) $request->header(Header::PARTIAL_ONLY)));
        $except = array_filter(explode(',', (string) $request->header(Header::PARTIAL_EXCEPT)));

        return ($only !== [] && ! in_array('flash', $only, true)) || in_array('flash', $except, true);
    }
}
