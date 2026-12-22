<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavRecentlyAddedPullRequests from '@/components/NavRecentlyAddedPullRequests.vue';
import NavRecentPullRequests from '@/components/NavRecentPullRequests.vue';
import NavUser from '@/components/NavUser.vue';
import SyncButton from '@/components/SyncButton.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { quickSwitcherShortcut, useQuickSwitcher } from '@/composables/useQuickSwitcher';
import { useSidebarSections } from '@/composables/useSidebarSections';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ChartColumn, FolderGit2, LayoutGrid, Search } from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const page = usePage<SharedData>();
const quickSwitcher = useQuickSwitcher();
const { showRecentlyAdded, showRecentlyViewed } = useSidebarSections();

const mainNavItems = computed<NavItem[]>(() => [
    {
        title: 'My pull requests',
        href: route('dashboard'),
        icon: LayoutGrid,
        badge: page.props.counts.awaiting_review,
        badgeLabel: 'awaiting your review',
    },
    { title: 'Repositories', href: route('repositories.index'), icon: FolderGit2 },
    { title: 'Stats', href: route('stats.index'), icon: ChartColumn },
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        variant="outline"
                        class="text-muted-foreground"
                        :tooltip="`Search (${quickSwitcherShortcut})`"
                        aria-haspopup="dialog"
                        aria-keyshortcuts="Meta+K Control+K"
                        @click="quickSwitcher.open()"
                    >
                        <Search />
                        <span>Search…</span>
                        <kbd class="ml-auto font-mono text-[0.625rem]" aria-hidden="true">{{ quickSwitcherShortcut }}</kbd>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
            <NavRecentlyAddedPullRequests v-if="showRecentlyAdded" />
            <NavRecentPullRequests v-if="showRecentlyViewed" :is-below-recently-added="showRecentlyAdded" />
        </SidebarContent>

        <SidebarFooter>
            <SyncButton />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
