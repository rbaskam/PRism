<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { Link, usePage } from '@inertiajs/vue3';
import type { LucideIcon } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * A page that lives in the header as an icon, beside the notifications bell: the Inbox and Settings. It is marked as
 * the current page the way the sidebar marks its own, and can carry a count.
 */
const props = withDefaults(
    defineProps<{
        href: string;
        label: string;
        icon: LucideIcon;
        count?: number;
        /** What the count counts, read out with it, e.g. "unread". */
        countLabel?: string;
    }>(),
    { count: 0, countLabel: '' },
);

const page = usePage();

const isCurrent = computed(() => page.url.startsWith(new URL(props.href, window.location.origin).pathname));
const description = computed(() => (props.count > 0 ? `${props.label}, ${props.count} ${props.countLabel}`.trim() : props.label));
</script>

<template>
    <Button
        as-child
        variant="ghost"
        size="icon"
        :class="cn('relative size-9', isCurrent && 'bg-sidebar-accent text-sidebar-accent-foreground hover:bg-sidebar-accent')"
    >
        <Link :href="href" :aria-label="description" :title="description" :aria-current="isCurrent ? 'page' : undefined">
            <component :is="icon" class="size-5!" aria-hidden="true" />
            <span
                v-if="count > 0"
                data-header-count
                aria-hidden="true"
                class="absolute top-0.5 right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[0.625rem] leading-none font-semibold text-white"
            >
                {{ count > 99 ? '99+' : count }}
            </span>
        </Link>
    </Button>
</template>
