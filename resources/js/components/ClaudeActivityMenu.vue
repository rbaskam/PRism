<script setup lang="ts">
import ElapsedTime from '@/components/pull-request/ElapsedTime.vue';
import RunnerSlots from '@/components/RunnerSlots.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useClaudeActivity } from '@/composables/useClaudeActivity';
import { claudeTaskKinds, claudeTaskUrl } from '@/lib/claude-activity';
import { ordinal } from '@/lib/pull-requests';
import { Link } from '@inertiajs/vue3';
import { Bot, CircleDashed, Settings } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * What Claude is doing right now, in the sidebar: how many reviews, questions, reply drafts and code changes are
 * running and waiting. Its menu shows each runner's work and the queue in the order it will start, and opens the pull
 * request on the tab the work shows up on. Hidden while Claude has nothing to do.
 */
const { running, queued, freeRunners, busyLabel } = useClaudeActivity();

const label = computed(() => {
    const parts = [
        running.value.length > 0 ? `${running.value.length} running` : null,
        queued.value.length > 0 ? `${queued.value.length} waiting` : null,
    ];

    return `Claude: ${parts.filter(Boolean).join(', ')}`;
});
</script>

<template>
    <SidebarMenuItem v-if="running.length + queued.length > 0" data-claude-activity>
        <DropdownMenu>
            <DropdownMenuTrigger as-child>
                <SidebarMenuButton class="text-muted-foreground" :tooltip="label">
                    <Bot class="text-violet-500" :class="{ 'animate-pulse': running.length > 0 }" />
                    <span>{{ label }}</span>
                </SidebarMenuButton>
            </DropdownMenuTrigger>
            <DropdownMenuContent side="right" align="end" class="w-80">
                <DropdownMenuLabel class="flex items-center justify-between gap-3 font-normal text-muted-foreground">
                    <span>{{ busyLabel }}</span>
                    <RunnerSlots />
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem v-for="task in running" :key="task.id" as-child>
                    <Link :href="claudeTaskUrl(task)" class="flex w-full items-start gap-2">
                        <component :is="claudeTaskKinds[task.kind].icon" class="mt-0.5 size-4 shrink-0 text-violet-500" aria-hidden="true" />
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="truncate text-sm">{{ task.title }}</span>
                            <span class="truncate text-xs text-muted-foreground"
                                >{{ claudeTaskKinds[task.kind].running }} · {{ task.reference }}</span
                            >
                        </span>
                        <ElapsedTime :since="task.since" class="shrink-0 pt-0.5 text-xs text-muted-foreground" />
                    </Link>
                </DropdownMenuItem>
                <div v-for="runner in freeRunners" :key="runner" class="flex items-center gap-2 px-2 py-1.5 text-xs text-muted-foreground">
                    <CircleDashed class="size-4 shrink-0" aria-hidden="true" />
                    Free runner
                </div>

                <template v-if="queued.length > 0">
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel class="font-normal text-muted-foreground">Waiting for a runner</DropdownMenuLabel>
                    <DropdownMenuItem v-for="(task, index) in queued" :key="task.id" as-child>
                        <Link :href="claudeTaskUrl(task)" class="flex w-full items-start gap-2">
                            <component
                                :is="claudeTaskKinds[task.kind].icon"
                                class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span class="truncate text-sm">{{ task.title }}</span>
                                <span class="truncate text-xs text-muted-foreground">
                                    {{ claudeTaskKinds[task.kind].queued }} · {{ task.reference }}
                                </span>
                            </span>
                            <span class="shrink-0 pt-0.5 text-xs text-muted-foreground">{{ index === 0 ? 'Next' : ordinal(index + 1) }}</span>
                        </Link>
                    </DropdownMenuItem>
                </template>

                <DropdownMenuSeparator />
                <DropdownMenuItem as-child>
                    <Link :href="route('settings.review')" class="flex w-full items-center gap-2 text-xs text-muted-foreground">
                        <Settings class="size-3.5" aria-hidden="true" />
                        Choose how many run at once
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    </SidebarMenuItem>
</template>
