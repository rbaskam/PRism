<script lang="ts">
/**
 * Where each pull request sat in each list the last time it was drawn, by list name and then by id. Kept outside the
 * component because every page draws the sidebar anew, and a list should still glide from the order it had on the
 * page before.
 */
const lastOffsets = new Map<string, Map<number, number>>();
</script>

<script setup lang="ts">
import UnseenFindingsDot from '@/components/pull-requests/UnseenFindingsDot.vue';
import { SidebarGroup, SidebarGroupLabel, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useClock } from '@/composables/useClock';
import { closedStateLabel, pullRequestStateIcon, shortTimeAgo, timeAgo } from '@/lib/pull-requests';
import type { RecentPullRequest } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { nextTick, onMounted, useTemplateRef, watch } from 'vue';

/**
 * A short list of pull requests in the sidebar, such as "Recently viewed". A dot marks the ones an AI review found
 * something new in. Hidden while the sidebar is collapsed to icons, where they'd all look the same.
 */
const props = defineProps<{
    /** Names the list, so it remembers where its rows were between pages. */
    name: string;
    label: string;
    pullRequests: RecentPullRequest[];
    /** What to say while the list is empty. */
    emptyHint: string;
    /** Show how long ago each pull request was added. */
    showAddedTime?: boolean;
    /** The list above this one: the open pull request is highlighted there when it is in both, so only one row looks selected. */
    listAbove?: RecentPullRequest[];
}>();

const page = usePage();
const list = useTemplateRef<HTMLElement>('list');
/** The "added" times move on as time passes, in step with the times on the page beside them. */
const now = useClock();

/**
 * When the order changes (a pull request is opened, or a new one arrives), each row slides from where it was to where
 * it is now instead of jumping there, and a pull request that is new to the list fades in. Nothing moves for people
 * who asked their system for less motion.
 */
function glideFromLastPositions(): void {
    const rows = [...(list.value?.querySelectorAll<HTMLElement>('[data-sidebar-pull-request]') ?? [])];
    const animates = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const previousOffsets = lastOffsets.get(props.name);
    const offsets = new Map(rows.map((row) => [Number(row.dataset.sidebarPullRequest), row.offsetTop]));

    if (animates && previousOffsets) {
        for (const row of rows) {
            const offset = row.offsetTop;
            const previous = previousOffsets.get(Number(row.dataset.sidebarPullRequest));

            if (previous === undefined) {
                row.animate(
                    [
                        { opacity: 0, transform: 'translateY(-6px)' },
                        { opacity: 1, transform: 'none' },
                    ],
                    { duration: 260, easing: 'ease-out' },
                );
            } else if (previous !== offset) {
                // The row on its way up passes over the ones it overtakes.
                row.style.zIndex = previous > offset ? '1' : '';
                row.animate([{ transform: `translateY(${previous - offset}px)` }, { transform: 'none' }], {
                    duration: 320,
                    easing: 'cubic-bezier(0.2, 0, 0, 1)',
                }).onfinish = () => (row.style.zIndex = '');
            }
        }
    }

    lastOffsets.set(props.name, offsets);
}

onMounted(glideFromLastPositions);
watch(
    () => props.pullRequests,
    () => nextTick(glideFromLastPositions),
);

function isActive(pullRequest: RecentPullRequest): boolean {
    const path = new URL(route('pull-requests.show', { pullRequest: pullRequest.id }), window.location.origin).pathname;

    return page.url.split(/[?#]/)[0] === path;
}

function isHighlighted(pullRequest: RecentPullRequest): boolean {
    return isActive(pullRequest) && !props.listAbove?.some((other) => other.id === pullRequest.id);
}

/** "Merged", "Closed" or "Draft", read out after the number since the icon alone shows it. */
function stateLabel(pullRequest: RecentPullRequest): string | null {
    return closedStateLabel(pullRequest)?.label ?? (pullRequest.is_draft ? 'Draft' : null);
}
</script>

<template>
    <SidebarGroup class="group-data-[collapsible=icon]:hidden">
        <SidebarGroupLabel>{{ label }}</SidebarGroupLabel>
        <slot name="action" />
        <Transition
            mode="out-in"
            enter-active-class="transition-opacity duration-200 ease-out motion-reduce:transition-none"
            enter-from-class="opacity-0"
            leave-active-class="transition-opacity duration-150 ease-in motion-reduce:transition-none"
            leave-to-class="opacity-0"
        >
            <div v-if="pullRequests.length" ref="list">
                <SidebarMenu>
                    <SidebarMenuItem
                        v-for="pullRequest in pullRequests"
                        :key="pullRequest.id"
                        :data-sidebar-pull-request="pullRequest.id"
                        class="rounded-md bg-sidebar"
                    >
                        <SidebarMenuButton
                            as-child
                            class="h-auto py-1.5 transition-[width,height,padding,color,background-color] duration-150"
                            :is-active="isHighlighted(pullRequest)"
                        >
                            <Link
                                :href="route('pull-requests.show', { pullRequest: pullRequest.id })"
                                :title="`${pullRequest.title} (${pullRequest.reference})`"
                                :aria-current="isActive(pullRequest) ? 'page' : undefined"
                            >
                                <component
                                    :is="pullRequestStateIcon(pullRequest)"
                                    class="mt-0.5 self-start text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <span class="flex min-w-0 flex-1 flex-col">
                                    <!--
                                        Two lines, so titles that start the same way can still be told apart. The menu
                                        button keeps its last child on one line, which this has to undo to wrap.
                                    -->
                                    <span class="line-clamp-2 wrap-break-word whitespace-normal">{{ pullRequest.title }}</span>
                                    <span class="flex min-w-0 gap-1 text-xs font-normal text-muted-foreground">
                                        <span class="shrink-0 tabular-nums">#{{ pullRequest.number }}</span>
                                        <span v-if="stateLabel(pullRequest)" class="shrink-0">· {{ stateLabel(pullRequest) }}</span>
                                        <span class="truncate">· {{ pullRequest.repository }}</span>
                                        <time
                                            v-if="showAddedTime && pullRequest.added_at"
                                            :datetime="pullRequest.added_at"
                                            class="ml-auto shrink-0 pl-1 tabular-nums"
                                        >
                                            {{ shortTimeAgo(pullRequest.added_at, now) }}
                                            <span class="sr-only">(added {{ timeAgo(pullRequest.added_at, now) }})</span>
                                        </time>
                                    </span>
                                </span>
                                <UnseenFindingsDot v-if="pullRequest.has_unseen_findings" class="mr-0.5" />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </div>
            <p v-else class="px-2 text-xs text-muted-foreground">{{ emptyHint }}</p>
        </Transition>
    </SidebarGroup>
</template>
