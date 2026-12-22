<script setup lang="ts">
import NavPullRequestList from '@/components/NavPullRequestList.vue';
import { SidebarGroupAction } from '@/components/ui/sidebar';
import { sendJson } from '@/lib/http';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';
import { X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * The pull requests the user opened most recently, so they can get back to ones they started reviewing without
 * searching for them again.
 */
const props = defineProps<{
    /** Whether "Recently added" is shown above this list. */
    isBelowRecentlyAdded: boolean;
}>();

const page = usePage<SharedData>();
const pullRequests = computed(() => page.props.recentPullRequests ?? []);
const listAbove = computed(() => (props.isBelowRecentlyAdded ? page.props.recentlyAddedPullRequests : undefined));
const clearing = ref(false);

/**
 * Clear the list, then reload only the list: reloading the whole page while on a pull request would count as viewing
 * it again and put it straight back.
 */
async function clear(): Promise<void> {
    clearing.value = true;

    try {
        await sendJson('DELETE', route('recent-pull-requests.destroy'));
    } catch {
        // The list stays as it was, which shows it wasn't cleared.
    }

    router.reload({ only: ['recentPullRequests'], onFinish: () => (clearing.value = false) });
}
</script>

<template>
    <NavPullRequestList
        name="recently-viewed"
        label="Recently viewed"
        :pull-requests="pullRequests"
        :list-above="listAbove"
        empty-hint="Pull requests you open appear here."
        data-recent-pull-requests
    >
        <template #action>
            <SidebarGroupAction
                v-if="pullRequests.length"
                as="button"
                type="button"
                :disabled="clearing"
                aria-label="Clear recently viewed pull requests"
                title="Clear recently viewed"
                class="text-sidebar-foreground/80 disabled:opacity-50"
                @click="clear"
            >
                <X />
            </SidebarGroupAction>
        </template>
    </NavPullRequestList>
</template>
