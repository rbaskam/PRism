<script setup lang="ts">
import { pageVisit } from '@/components/pull-request/utils';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';
import { useStorage } from '@vueuse/core';
import { ArrowUpCircle, Loader2, RotateCw, TriangleAlert } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * Asks when to install a new version once it has downloaded: restart now, or later, when it is installed as the app
 * quits. It asks once per version. After "Later", the sidebar and Settings → About still offer the restart.
 */
const page = usePage<SharedData>();

/** The version the user chose to install later, so they aren't asked about it again. */
const postponedVersion = useStorage('prism.update-postponed', '');

const open = ref(false);
const installing = ref(false);
const laterButton = ref<InstanceType<typeof Button> | null>(null);
const tasksRunning = computed(() => page.props.claudeActivity.running.length);

watch(
    () => page.props.updateReady,
    (version) => {
        if (version && version !== postponedVersion.value) {
            open.value = true;
        }
    },
    { immediate: true },
);

/** Closing the dialog in any way is choosing "Later". */
watch(open, (isOpen, wasOpen) => {
    if (wasOpen && !isOpen) {
        postponedVersion.value = page.props.updateReady ?? '';
    }
});

/**
 * The prompt can appear while the user is typing, and a stray Enter or Space presses the button that has focus.
 * "Later" is the one that does no harm: it neither restarts the app nor leaves the page.
 */
function focusLater(event: Event): void {
    event.preventDefault();
    (laterButton.value?.$el as HTMLElement | undefined)?.focus();
}

function restartNow(): void {
    router.post(
        route('updates.install'),
        {},
        pageVisit({
            onStart: () => (installing.value = true),
            onFinish: () => {
                installing.value = false;
                open.value = false;
            },
        }),
    );
}

function seeWhatChanged(): void {
    open.value = false;
    router.visit(route('settings.about'));
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent v-if="page.props.updateReady" class="max-w-md" @open-auto-focus="focusLater">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <ArrowUpCircle class="size-5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    Version {{ page.props.updateReady }} is ready to install
                </DialogTitle>
                <DialogDescription>
                    {{ page.props.name }} has downloaded the new version. Restart now to install it, or carry on and it is installed when you quit
                    {{ page.props.name }}. Either way, your data and settings are kept.
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="tasksRunning > 0"
                class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
            >
                <TriangleAlert class="mt-0.5 size-4 shrink-0" />
                <span>
                    Claude is working on {{ tasksRunning }} {{ tasksRunning === 1 ? 'task' : 'tasks' }}. Restarting stops
                    {{ tasksRunning === 1 ? 'it' : 'them' }}.
                </span>
            </p>

            <DialogFooter class="items-center gap-2 sm:justify-between">
                <Button variant="link" class="px-0" @click="seeWhatChanged">See what changed</Button>
                <div class="flex items-center gap-2">
                    <Button ref="laterButton" variant="outline" @click="open = false">Later</Button>
                    <Button :disabled="installing" @click="restartNow">
                        <Loader2 v-if="installing" class="animate-spin" />
                        <RotateCw v-else />
                        Restart now
                    </Button>
                </div>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
