<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import ContainerNotice from '@/components/ContainerNotice.vue';
import FlashMessages from '@/components/FlashMessages.vue';
import GithubReconnectNotice from '@/components/GithubReconnectNotice.vue';
import QuickSwitcher from '@/components/QuickSwitcher.vue';
import UpdateReadyDialog from '@/components/UpdateReadyDialog.vue';
import WhatsNewDialog from '@/components/WhatsNewDialog.vue';
import { useActivityHeartbeat } from '@/composables/useActivityHeartbeat';
import type { BreadcrumbItemType } from '@/types';
import { usePoll } from '@inertiajs/vue3';

interface Props {
    breadcrumbs?: BreadcrumbItemType[];
}

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

// Keep the counts (awaiting reviews, unread inbox and alerts), what Claude is working on, the sidebar's lists of
// recently added and viewed pull requests and the "Update available" notice fresh, which changes once the update
// has downloaded. That is also when the app asks whether to restart (UpdateReadyDialog). The account says whether GitHub
// still accepts its token (GithubReconnectNotice).
usePoll(30000, { only: ['github', 'counts', 'claudeActivity', 'recentPullRequests', 'recentlyAddedPullRequests', 'update', 'updateReady'] });

// Clicking, typing and scrolling count as using the app, so the app lock doesn't kick in while it's in use.
useActivityHeartbeat();
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar">
            <AppSidebarHeader :breadcrumbs="breadcrumbs">
                <template #actions>
                    <slot name="header-actions" />
                </template>
            </AppSidebarHeader>
            <ContainerNotice />
            <GithubReconnectNotice />
            <slot />
        </AppContent>
        <FlashMessages />
        <WhatsNewDialog />
        <UpdateReadyDialog />
        <QuickSwitcher />
    </AppShell>
</template>
