<script setup lang="ts">
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { ReviewFinding } from '@/types';
import { ref } from 'vue';
import { useDialog } from './page-view';
import PostFindingForm from './PostFindingForm.vue';

/**
 * Lets the user edit an AI finding before it is written to the pull request on GitHub.
 */
const props = defineProps<{
    pullRequestId: number;
    finding: ReviewFinding | null;
}>();

const open = useDialog(props.pullRequestId, 'post-finding');
const form = ref<InstanceType<typeof PostFindingForm> | null>(null);

function setOpen(isOpen: boolean): void {
    if (!isOpen) {
        form.value?.close();
    }

    open.value = isOpen;
}
</script>

<template>
    <Dialog :open="open" @update:open="setOpen">
        <DialogContent class="max-h-[90vh] max-w-2xl overflow-y-auto">
            <DialogHeader>
                <DialogTitle>Post finding to the pull request</DialogTitle>
                <DialogDescription>Edit the comment before it goes to GitHub. It's posted under your account.</DialogDescription>
            </DialogHeader>

            <PostFindingForm v-if="finding" :key="finding.id" ref="form" :pull-request-id="pullRequestId" :finding="finding" />
        </DialogContent>
    </Dialog>
</template>
