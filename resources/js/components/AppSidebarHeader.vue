<script setup lang="ts">
import AlertsBell from '@/components/AlertsBell.vue';
import HeaderIconLink from '@/components/HeaderIconLink.vue';
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItemType, SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { Inbox, Settings } from 'lucide-vue-next';
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItemType[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

const page = usePage<SharedData>();

/** The one that is cut short in a narrow window, usually a repository's name. The others keep their few letters. */
const longestTitle = computed(() =>
    props.breadcrumbs.map((item) => item.title).reduce((longest, title) => (title.length > longest.length ? title : longest), ''),
);
</script>

<template>
    <header
        class="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/70 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
    >
        <div class="flex min-w-0 items-center gap-2">
            <SidebarTrigger class="-ml-1 shrink-0" />
            <template v-if="breadcrumbs.length > 0">
                <Breadcrumb class="min-w-0">
                    <BreadcrumbList class="flex-nowrap">
                        <template v-for="(item, index) in breadcrumbs" :key="index">
                            <BreadcrumbItem :class="item.title === longestTitle ? 'min-w-0' : 'shrink-0'">
                                <template v-if="index === breadcrumbs.length - 1">
                                    <BreadcrumbPage class="truncate" :title="item.title">{{ item.title }}</BreadcrumbPage>
                                </template>
                                <template v-else>
                                    <BreadcrumbLink :href="item.href" class="truncate" :title="item.title">
                                        {{ item.title }}
                                    </BreadcrumbLink>
                                </template>
                            </BreadcrumbItem>
                            <BreadcrumbSeparator v-if="index !== breadcrumbs.length - 1" />
                        </template>
                    </BreadcrumbList>
                </Breadcrumb>
            </template>
        </div>
        <div class="ml-auto flex shrink-0 items-center gap-2">
            <slot name="actions" />
            <!-- The Inbox and Settings sit here as icons, which leaves the sidebar to the pull requests. -->
            <nav class="flex items-center gap-0.5" aria-label="Inbox, notifications and settings">
                <HeaderIconLink
                    :href="route('inbox.index')"
                    label="Inbox"
                    :icon="Inbox"
                    :count="page.props.counts.unread_inbox"
                    count-label="unread"
                    data-header-link="inbox"
                />
                <AlertsBell />
                <HeaderIconLink :href="route('settings')" label="Settings" :icon="Settings" data-header-link="settings" />
            </nav>
        </div>
    </header>
</template>
