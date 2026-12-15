<?php

namespace App\Services;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\PullRequest;

/**
 * Raises alerts. Each one is kept for the bell in the header and, when desktop notifications are on, shown on the
 * desktop as well: clicking it there opens the alert (see OpenNotificationTarget). Kinds of alert the user switched
 * off in Settings → Notifications aren't raised at all.
 */
class Alerts
{
    public function __construct(
        private readonly AppSettings $settings,
        private readonly DesktopNotifier $notifier,
    ) {}

    /**
     * @param  string|null  $url  Where clicking the alert goes, under the bell or on the desktop: a path in the app,
     *                            or a github.com link.
     */
    public function raise(AlertType $type, string $title, string $body, ?string $url = null, ?PullRequest $pullRequest = null): ?Alert
    {
        if (! $this->settings->wantsAlert($type)) {
            return null;
        }

        $alert = Alert::query()->create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'pull_request_id' => $pullRequest?->id,
        ]);

        if ($this->settings->sendsDesktopNotifications()) {
            $this->notifier->send($title, $body, DesktopNotifier::ALERT_REFERENCE.$alert->id);
        }

        return $alert;
    }

    /**
     * The path to a pull request in the app, opened on one of its tabs: findings, files, questions, changes,
     * conversation, description or history.
     */
    public static function pullRequestUrl(PullRequest $pullRequest, ?string $tab = null): string
    {
        return route('pull-requests.show', array_filter(['pullRequest' => $pullRequest->id, 'tab' => $tab]), absolute: false);
    }
}
