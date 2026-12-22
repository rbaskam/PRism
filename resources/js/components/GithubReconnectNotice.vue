<script setup lang="ts">
import { Button } from '@/components/ui/button';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';

/**
 * Shown on every page while GitHub refuses the saved token: nothing syncs, so what the pages list is getting old.
 */
const page = usePage<SharedData>();
</script>

<template>
    <div
        v-if="page.props.github?.needs_reconnect"
        class="mx-4 mt-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm text-amber-900 lg:mx-6 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
        role="alert"
        data-reconnect-github
    >
        <AlertTriangle class="size-4 shrink-0" />
        <p class="min-w-0 grow basis-64">
            <span class="font-medium">GitHub no longer accepts your token.</span>
            It expired or was revoked, so PRism has stopped syncing.
        </p>
        <Button
            size="sm"
            variant="outline"
            class="h-7 border-amber-300 bg-transparent text-xs hover:bg-amber-100 hover:text-amber-950 dark:border-amber-500/40 dark:hover:bg-amber-500/20 dark:hover:text-amber-100"
            as-child
        >
            <Link :href="route('onboarding.github')">Reconnect GitHub</Link>
        </Button>
    </div>
</template>
