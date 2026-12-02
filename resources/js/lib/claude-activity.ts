import type { ClaudeTask, ClaudeTaskKind } from '@/types';
import { MessageCircleQuestion, MessageSquareReply, Sparkles, Wrench, type LucideIcon } from 'lucide-vue-next';

/** How each kind of work for Claude is named while it runs and while it waits, and the pull request tab it shows on. */
export const claudeTaskKinds: Record<ClaudeTaskKind, { running: string; queued: string; icon: LucideIcon; tab: string }> = {
    review: { running: 'Reviewing', queued: 'Review', icon: Sparkles, tab: 'findings' },
    question: { running: 'Answering a question', queued: 'Question', icon: MessageCircleQuestion, tab: 'questions' },
    reply: { running: 'Drafting a reply', queued: 'Reply draft', icon: MessageSquareReply, tab: 'conversation' },
    change: { running: 'Changing code', queued: 'Code change', icon: Wrench, tab: 'changes' },
};

/** The pull request page, on the tab where this work shows up. */
export function claudeTaskUrl(task: ClaudeTask): string {
    return route('pull-requests.show', { pullRequest: task.pull_request_id, tab: claudeTaskKinds[task.kind].tab });
}
