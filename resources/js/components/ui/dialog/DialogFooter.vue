<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { cn } from '@/lib/utils';
import type { HTMLAttributes } from 'vue';

const props = defineProps<{
    class?: HTMLAttributes['class'];
    /**
     * Keep the buttons in sight at the bottom of a dialog that scrolls. The offsets undo the dialog's padding, and the
     * shadows cover the focus ring of a field that scrolls behind it.
     */
    pinned?: boolean;
    /** Why the button here didn't do what it's for. It stays in sight above the buttons. */
    problem?: string | null;
}>();
</script>

<template>
    <div
        :class="
            cn(
                'flex flex-col-reverse flex-wrap sm:flex-row sm:justify-end sm:gap-x-2',
                props.pinned && 'sticky -bottom-6 z-10 -mb-6 border-t bg-background py-4 shadow-[0.25rem_0_hsl(var(--background)),-0.25rem_0_hsl(var(--background))]',
                props.class,
            )
        "
    >
        <InputError v-if="props.problem" :message="props.problem" class="basis-full wrap-anywhere" />
        <slot />
    </div>
</template>
