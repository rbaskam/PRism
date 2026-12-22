<script setup lang="ts">
import ClaudeActivityMenu from '@/components/ClaudeActivityMenu.vue';
import { pageVisit, showLockScreenIfLocked } from '@/components/pull-request/utils';
import { SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { postJson } from '@/lib/http';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { ArrowUpCircle, Lock, RefreshCw } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const page = usePage<SharedData>();
const syncing = ref(false);
const locking = ref(false);
const lockShortcut = navigator.platform.toLowerCase().includes('mac') ? '⌘L' : 'Ctrl+L';

/** A downloaded version only needs a restart; any other new version is one to read about first. */
const updateNotice = computed(() => {
    if (page.props.updateReady) {
        return `Restart to update: v${page.props.updateReady}`;
    }

    return page.props.update ? `Update available: v${page.props.update.version}` : null;
});

/**
 * Repositories sync in the background; reload the page shortly after to pick up the results. A pull request's page keeps
 * its changed files and conversation, so a half-written comment stays, and reads them again itself when they changed.
 */
function reloadOnceSynced(): void {
    syncing.value = true;

    setTimeout(() => {
        syncing.value = false;
        router.reload(pageVisit());
    }, 4000);
}

function sync(): void {
    router.post(
        route('sync'),
        {},
        pageVisit({
            onStart: () => (syncing.value = true),
            onFinish: reloadOnceSynced,
        }),
    );
}

/**
 * Coming back to the app, e.g. after approving a pull request on github.com, syncs with GitHub so the change shows
 * straight away. The server decides whether it's been long enough since the last time.
 */
useEventListener(window, 'focus', async () => {
    if (syncing.value) {
        return;
    }

    try {
        const result = await postJson<{ syncing: boolean }>(route('sync.on-return'));

        if (result.syncing) {
            reloadOnceSynced();
        }
    } catch (error) {
        // The next scheduled sync picks the changes up instead.
        showLockScreenIfLocked(error);
    }
});

function lock(): void {
    router.post(
        route('lock.store'),
        {},
        {
            onStart: () => (locking.value = true),
            onFinish: () => (locking.value = false),
        },
    );
}

/** ⌘/Ctrl+L locks the app, unless the user is typing somewhere. */
useEventListener(window, 'keydown', (event: KeyboardEvent) => {
    if (
        !page.props.appLock?.enabled ||
        locking.value ||
        event.key?.toLowerCase() !== 'l' ||
        !(event.metaKey || event.ctrlKey) ||
        event.altKey ||
        event.shiftKey
    ) {
        return;
    }

    if ((event.target as HTMLElement | null)?.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"])')) {
        return;
    }

    event.preventDefault();
    lock();
});
</script>

<template>
    <SidebarMenu>
        <SidebarMenuItem v-if="updateNotice">
            <SidebarMenuButton
                as-child
                :tooltip="updateNotice"
                class="bg-emerald-50 font-medium text-emerald-800 hover:bg-emerald-100 hover:text-emerald-900 dark:bg-emerald-500/15 dark:text-emerald-300 dark:hover:bg-emerald-500/25 dark:hover:text-emerald-200"
            >
                <Link :href="route('settings.about')">
                    <ArrowUpCircle class="text-emerald-600 dark:text-emerald-400" />
                    <span>{{ updateNotice }}</span>
                </Link>
            </SidebarMenuButton>
        </SidebarMenuItem>
        <ClaudeActivityMenu />
        <SidebarMenuItem>
            <SidebarMenuButton :disabled="syncing" tooltip="Sync with GitHub" @click="sync">
                <RefreshCw :class="{ 'animate-spin': syncing }" />
                <span>{{ syncing ? 'Syncing…' : 'Sync with GitHub' }}</span>
            </SidebarMenuButton>
        </SidebarMenuItem>
        <SidebarMenuItem v-if="page.props.appLock?.enabled">
            <SidebarMenuButton :disabled="locking" :tooltip="`Lock (${lockShortcut})`" @click="lock">
                <Lock />
                <span>Lock</span>
                <kbd class="ml-auto font-mono text-[0.625rem] text-muted-foreground">{{ lockShortcut }}</kbd>
            </SidebarMenuButton>
        </SidebarMenuItem>
    </SidebarMenu>
</template>
