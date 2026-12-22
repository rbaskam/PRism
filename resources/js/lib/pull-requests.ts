import type { FindingSeverity, FindingStatus, PullRequest, ReviewAttention } from '@/types';
import {
    CircleCheck,
    GitMerge,
    GitPullRequest,
    GitPullRequestClosed,
    GitPullRequestDraft,
    MessageSquareDiff,
    type LucideIcon,
} from 'lucide-vue-next';

export interface AttentionStyle {
    label: string;
    /** Badge variant from components/ui/badge. */
    badge: 'danger' | 'success' | 'warning' | 'info' | 'secondary' | 'muted';
    /** Tailwind classes for the coloured edge on list rows and cards. */
    border: string;
    /** Tailwind classes for a small status dot. */
    dot: string;
}

/**
 * Colours for where a pull request stands for the user: red while awaiting their review,
 * green once they approved it.
 */
export const attentionStyles: Record<ReviewAttention, AttentionStyle> = {
    awaiting: { label: 'Awaiting your review', badge: 'danger', border: 'border-l-red-500', dot: 'bg-red-500' },
    approved: { label: 'Approved by you', badge: 'success', border: 'border-l-emerald-500', dot: 'bg-emerald-500' },
    changes_requested: { label: 'You requested changes', badge: 'warning', border: 'border-l-amber-500', dot: 'bg-amber-500' },
    commented: { label: 'You commented', badge: 'info', border: 'border-l-sky-500', dot: 'bg-sky-500' },
    assigned: { label: 'Assigned to you', badge: 'secondary', border: 'border-l-teal-500', dot: 'bg-teal-500' },
    mentioned: { label: 'Mentioned you', badge: 'muted', border: 'border-l-pink-500', dot: 'bg-pink-500' },
    authored: { label: 'Your pull request', badge: 'secondary', border: 'border-l-violet-500', dot: 'bg-violet-500' },
    none: { label: 'Not involved', badge: 'muted', border: 'border-l-transparent', dot: 'bg-muted-foreground/40' },
};

/**
 * On the user's own open pull request, whether reviewers approved it or asked for changes; null while it waits for
 * reviews, and on anyone else's pull request.
 */
export function ownReviewDecision(
    pullRequest: Pick<PullRequest, 'attention' | 'state' | 'review_decision'>,
): { label: string; badge: 'success' | 'warning'; icon: LucideIcon; title: string } | null {
    if (pullRequest.attention !== 'authored' || pullRequest.state !== 'open') {
        return null;
    }

    switch (pullRequest.review_decision) {
        case 'APPROVED':
            return { label: 'Approved', badge: 'success', icon: CircleCheck, title: 'Reviewers approved your pull request' };
        case 'CHANGES_REQUESTED':
            return {
                label: 'Changes requested',
                badge: 'warning',
                icon: MessageSquareDiff,
                title: 'A reviewer asked for changes to your pull request',
            };
        default:
            return null;
    }
}

export const severityStyles: Record<FindingSeverity, { label: string; badge: 'destructive' | 'danger' | 'warning' | 'info' | 'muted' }> = {
    critical: { label: 'Critical', badge: 'destructive' },
    high: { label: 'High', badge: 'danger' },
    medium: { label: 'Medium', badge: 'warning' },
    low: { label: 'Low', badge: 'info' },
};

/**
 * A finding nobody has decided on yet is "unread", the opposite of "read". "New" is kept for the findings a review
 * reported for the first time, which is a different count.
 */
export const findingStatusLabels: Record<FindingStatus, string> = {
    new: 'Unread',
    read: 'Read',
    not_useful: 'Not useful',
    not_blocker: 'Not a blocker',
};

export function checksLabel(state: string | null): { label: string; badge: 'success' | 'danger' | 'warning' | 'muted' } | null {
    switch (state) {
        case 'SUCCESS':
            return { label: 'Checks passing', badge: 'success' };
        case 'FAILURE':
        case 'ERROR':
            return { label: 'Checks failing', badge: 'danger' };
        case 'PENDING':
        case 'EXPECTED':
            return { label: 'Checks running', badge: 'warning' };
        default:
            return null;
    }
}

/** "Merged" or "Closed" for a pull request that is no longer open, with its Badge variant; null while it's open. */
export function closedStateLabel(pullRequest: Pick<PullRequest, 'state' | 'merged_at'>): { label: string; badge: 'merged' | 'muted' } | null {
    if (pullRequest.state === 'open') {
        return null;
    }

    return pullRequest.merged_at ? { label: 'Merged', badge: 'merged' } : { label: 'Closed', badge: 'muted' };
}

/** "owner/repo#123" */
/** The GitHub-style icon for a pull request's state: open, draft, merged or closed. */
export function pullRequestStateIcon(pullRequest: { state: string; merged_at: string | null; is_draft: boolean }): LucideIcon {
    if (pullRequest.state !== 'open') {
        return pullRequest.merged_at ? GitMerge : GitPullRequestClosed;
    }

    return pullRequest.is_draft ? GitPullRequestDraft : GitPullRequest;
}

export function pullRequestReference(pullRequest: PullRequest): string {
    return `${pullRequest.repository?.full_name ?? ''}#${pullRequest.number}`;
}

const relativeTime = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

/** Whole units in seconds, largest first. */
const elapsedUnits = [
    ['year', 60 * 60 * 24 * 365],
    ['month', 60 * 60 * 24 * 30],
    ['week', 60 * 60 * 24 * 7],
    ['day', 60 * 60 * 24],
    ['hour', 60 * 60],
    ['minute', 60],
] as const;

/**
 * How long a time is in its largest whole unit, rounded down, so every label on the page says the same about the same
 * moment. Weeks, months and years are only used from two of them, so 10 days isn't shortened to "1 week". Null for
 * under a minute.
 */
function inWholeUnits(seconds: number): { count: number; unit: (typeof elapsedUnits)[number][0] } | null {
    for (const [unit, size] of elapsedUnits) {
        const count = Math.floor(seconds / size);

        if (count >= (unit === 'year' || unit === 'month' || unit === 'week' ? 2 : 1)) {
            return { count, unit };
        }
    }

    return null;
}

/**
 * "3 hours ago", "yesterday", "just now". Pass the time from useClock() as `now` for a label that stays on screen, so
 * it moves on as time passes.
 */
export function timeAgo(iso: string | null | undefined, now: number = Date.now()): string {
    if (!iso) {
        return '';
    }

    const seconds = (new Date(iso).getTime() - now) / 1000;
    const elapsed = inWholeUnits(Math.abs(seconds));

    return elapsed ? relativeTime.format(seconds < 0 ? -elapsed.count : elapsed.count, elapsed.unit) : 'just now';
}

/** "3 days", "5 hours", "20 minutes": how long something has waited since then. Empty for under a minute, or with no time. */
export function waitingTime(iso: string | null | undefined, now: number = Date.now()): string {
    const elapsed = iso ? inWholeUnits((now - new Date(iso).getTime()) / 1000) : null;

    return elapsed ? `${elapsed.count} ${elapsed.unit}${elapsed.count === 1 ? '' : 's'}` : '';
}

/** "Mon 20 Oct, 14:05", for when a snooze ends. */
export function formatSnoozedUntil(iso: string): string {
    return new Date(iso).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

/** "2m 14s" */
export function formatDuration(milliseconds: number | null | undefined): string {
    if (milliseconds == null) {
        return '';
    }

    const totalSeconds = Math.round(milliseconds / 1000);
    const minutes = Math.floor(totalSeconds / 60);
    const seconds = totalSeconds % 60;

    return minutes > 0 ? `${minutes}m ${seconds}s` : `${seconds}s`;
}

/** "45s", "12m", "3h 12m", "2d 4h": for totals too long to read as minutes and seconds. */
export function formatLongDuration(milliseconds: number | null | undefined): string {
    if (milliseconds == null) {
        return '';
    }

    const totalMinutes = Math.round(milliseconds / 60000);

    if (totalMinutes < 1) {
        return `${Math.round(milliseconds / 1000)}s`;
    }

    if (totalMinutes < 60) {
        return `${totalMinutes}m`;
    }

    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;

    if (hours < 24) {
        return minutes > 0 ? `${hours}h ${minutes}m` : `${hours}h`;
    }

    const days = Math.floor(hours / 24);

    return hours % 24 > 0 ? `${days}d ${hours % 24}h` : `${days}d`;
}

/** "now", "5m", "2h", "3d": a time ago short enough for a sidebar row. */
export function shortTimeAgo(iso: string | null | undefined, now: number = Date.now()): string {
    if (!iso) {
        return '';
    }

    const minutes = Math.floor((now - new Date(iso).getTime()) / 60000);

    if (minutes < 1) {
        return 'now';
    }

    if (minutes < 60) {
        return `${minutes}m`;
    }

    return minutes < 60 * 24 ? `${Math.floor(minutes / 60)}h` : `${Math.floor(minutes / (60 * 24))}d`;
}

/** "1st", "2nd", "3rd", "4th", "11th", "22nd" */
export function ordinal(position: number): string {
    const lastTwo = position % 100;
    const suffix = lastTwo >= 11 && lastTwo <= 13 ? 'th' : (['th', 'st', 'nd', 'rd'][position % 10] ?? 'th');

    return `${position}${suffix}`;
}
