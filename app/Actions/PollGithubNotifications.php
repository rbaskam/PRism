<?php

namespace App\Actions;

use App\Enums\AlertType;
use App\Jobs\SyncRepository;
use App\Models\GithubAccount;
use App\Models\GithubNotification;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\Alerts;
use App\Services\AppSettings;
use App\Services\Github\GithubClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Pulls the user's GitHub notifications, raises the desktop alerts the user switched on, and syncs the repository
 * of every pull request with new activity: a new review request, a comment, or the pull request being merged or
 * closed. Merged and closed pull requests then leave the lists within a minute or two, without a full sync.
 */
class PollGithubNotifications
{
    public function __construct(
        private readonly GithubClient $github,
        private readonly AppSettings $settings,
        private readonly Alerts $alerts,
    ) {}

    public function handle(GithubAccount $account): void
    {
        $isFirstPoll = $account->notifications_polled_at === null;
        $result = $this->github->notifications($isFirstPoll ? null : $account->notifications_last_modified);

        $repositoriesToSync = collect();

        // Oldest first (GitHub sends the newest first), so the alerts are listed in the order things happened.
        foreach (array_reverse($result['notifications']) as $thread) {
            $notification = $this->store($thread);
            $previousReason = $notification->getPrevious()['reason'] ?? $notification->reason;
            // Before linking it, which saves it again.
            $isNews = $notification->wasRecentlyCreated || $notification->wasChanged('github_updated_at');

            if ($notification->subject_type === 'PullRequest' && $isNews) {
                $repositoriesToSync->push($notification->repository_full_name);
            }

            $this->linkPullRequest($notification);

            if ($isNews) {
                $this->noteActivity($notification);
            }

            $alert = AlertType::fromGithubReason($notification->reason);

            if (! $notification->is_unread || $alert === null) {
                continue;
            }

            if ($notification->desktop_notified_at !== null && $notification->desktop_notified_at->gte($notification->github_updated_at)) {
                continue;
            }

            // GitHub has one notification per pull request and changes its reason, e.g. from a comment to a review
            // request: that's news too, even when an alert about the pull request was raised or switched off before.
            $isNew = $notification->desktop_notified_at === null || AlertType::fromGithubReason($previousReason) !== $alert;
            $title = $alert->title($notification->reason);

            // Once the user is mentioned on their own pull request, GitHub gives that reason for everything after it.
            if (! $isNew && ! $alert->alertsOnEveryUpdate() && $notification->pullRequest?->is_authored_by_me) {
                $alert = AlertType::MyPullRequests;
                $title = $alert->title('author');
            }

            if (! $isFirstPoll && $this->wantsAlert($alert, $isNew)) {
                $this->alerts->raise(
                    $alert,
                    $title,
                    "{$notification->repository_full_name}: {$notification->subject_title}",
                    $this->alertUrl($notification, $alert),
                    $notification->pullRequest,
                );
            }

            // GitHub's own time rather than this computer's, since the next update's time is compared with it.
            $notification->update(['desktop_notified_at' => $notification->github_updated_at]);
        }

        // Last, so a poll that stops halfway starts over instead of skipping the rest.
        $account->update([
            'notifications_polled_at' => now(),
            'notifications_last_modified' => $result['last_modified'],
        ]);

        Repository::query()
            ->tracked()
            ->whereIn('full_name', $repositoriesToSync->unique())
            ->each(fn (Repository $repository) => SyncRepository::dispatch($repository));
    }

    /**
     * @param  array<string, mixed>  $thread
     */
    private function store(array $thread): GithubNotification
    {
        $repositoryName = $thread['repository']['full_name'];
        $subjectUrl = $thread['subject']['url'] ?? null;

        $notification = GithubNotification::query()->updateOrCreate(['github_id' => (string) $thread['id']], [
            'reason' => $thread['reason'],
            'subject_type' => $thread['subject']['type'],
            'subject_title' => Str::limit($thread['subject']['title'], 250),
            'subject_url' => $subjectUrl,
            'html_url' => $this->htmlUrl($subjectUrl, $thread['repository']['html_url'] ?? null),
            'repository_full_name' => $repositoryName,
            'is_unread' => (bool) $thread['unread'],
            'github_updated_at' => Carbon::parse($thread['updated_at']),
        ]);

        return $notification;
    }

    /**
     * Link the notification to its pull request once that pull request has synced. This is a separate save from
     * store(), so it runs after handle() has checked what store() changed.
     */
    private function linkPullRequest(GithubNotification $notification): void
    {
        if ($notification->pull_request_id === null && ($number = $notification->pullRequestNumber()) !== null) {
            $notification->update(['pull_request_id' => PullRequest::query()
                ->whereRelation('repository', 'full_name', $notification->repository_full_name)
                ->where('number', $number)
                ->value('id')]);
        }
    }

    /**
     * Something happened on the pull request since PRism last read it, so its saved conversation is out of date and is
     * read again when it is opened. A sync finds that out too, but only for open pull requests in tracked
     * repositories: people comment on merged ones as well.
     */
    private function noteActivity(GithubNotification $notification): void
    {
        $pullRequest = $notification->pullRequest;

        if ($pullRequest?->github_updated_at?->lt($notification->github_updated_at)) {
            $pullRequest->update(['github_updated_at' => $notification->github_updated_at]);
        }
    }

    /**
     * Review requests and mentions alert when they first arrive; later activity on the same pull request only
     * alerts when the user asked for it. Other alert types report every update.
     */
    private function wantsAlert(AlertType $alert, bool $isNew): bool
    {
        if (! $this->settings->wantsAlert($alert)) {
            return false;
        }

        return $isNew || $alert->alertsOnEveryUpdate() || $this->settings->alertsOnFollowUpActivity();
    }

    /**
     * Pull requests open in the app, on the Conversation tab for comments and mentions; one that hasn't synced yet is
     * fetched when the alert is opened. Anything else (issues, releases…) opens on github.com.
     */
    private function alertUrl(GithubNotification $notification, AlertType $alert): ?string
    {
        if ($notification->pullRequest !== null) {
            $isAboutComments = in_array($alert, [AlertType::Mentions, AlertType::MyPullRequests, AlertType::Commented], true);

            return Alerts::pullRequestUrl($notification->pullRequest, $isAboutComments ? 'conversation' : null);
        }

        if ($notification->subject_type === 'PullRequest') {
            return route('inbox.open', $notification, absolute: false);
        }

        return $notification->html_url;
    }

    /**
     * Turn an API URL such as https://api.github.com/repos/acme/app/pulls/12 into its github.com page.
     */
    private function htmlUrl(?string $subjectUrl, ?string $repositoryUrl): ?string
    {
        if ($subjectUrl === null || ! str_starts_with($subjectUrl, GithubClient::BASE_URL.'/repos/')) {
            return $repositoryUrl;
        }

        return Str::of($subjectUrl)
            ->replace(GithubClient::BASE_URL.'/repos/', 'https://github.com/')
            ->replaceMatches('#/pulls/(\d+)$#', '/pull/$1')
            ->toString();
    }
}
