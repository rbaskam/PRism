<script setup lang="ts">
import NavPullRequestList from '@/components/NavPullRequestList.vue';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * The open pull requests that came to involve the user in the last week, newest first: the ones they were just asked
 * to review, and the ones that were just opened.
 */
const page = usePage<SharedData>();
const pullRequests = computed(() => page.props.recentlyAddedPullRequests ?? []);
</script>

<template>
    <NavPullRequestList
        name="recently-added"
        label="Recently added"
        :pull-requests="pullRequests"
        empty-hint="Nothing new in the last week."
        show-added-time
        data-recently-added-pull-requests
    />
</template>
