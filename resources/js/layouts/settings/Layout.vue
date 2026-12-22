<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Bell, Bot, FileCode2, Github, Info, Palette, ShieldCheck } from 'lucide-vue-next';

const sidebarNavItems: NavItem[] = [
    { title: 'GitHub', href: route('settings.github'), icon: Github },
    { title: 'Claude', href: route('settings.claude'), icon: Bot },
    { title: 'PR review', href: route('settings.review'), icon: FileCode2 },
    { title: 'Notifications', href: route('settings.notifications'), icon: Bell },
    { title: 'Security', href: route('settings.security'), icon: ShieldCheck },
    { title: 'Appearance', href: route('appearance'), icon: Palette },
    { title: 'About', href: route('settings.about'), icon: Info },
];

const page = usePage();

function isActive(item: NavItem): boolean {
    return page.url.startsWith(new URL(item.href, window.location.origin).pathname);
}
</script>

<template>
    <div class="p-4 md:p-6">
        <Heading title="Settings" description="Connections, the AI review prompt and what the app may write to GitHub" />

        <div class="flex flex-col lg:flex-row lg:gap-12">
            <aside class="w-full lg:w-48 lg:shrink-0">
                <!-- A row that wraps while the window is narrow, so the page's own content starts near the top. -->
                <nav aria-label="Settings" class="flex flex-row flex-wrap gap-1 lg:flex-col">
                    <Button
                        v-for="item in sidebarNavItems"
                        :key="item.href"
                        variant="ghost"
                        :class="[
                            'justify-start px-3 lg:w-full lg:px-4',
                            { 'bg-sidebar-accent font-medium text-sidebar-accent-foreground hover:bg-sidebar-accent': isActive(item) },
                        ]"
                        as-child
                    >
                        <Link :href="item.href" :aria-current="isActive(item) ? 'page' : undefined">
                            <component :is="item.icon" />
                            {{ item.title }}
                        </Link>
                    </Button>
                </nav>
            </aside>

            <Separator class="mt-4 mb-6 lg:hidden" />

            <div class="min-w-0 flex-1 lg:max-w-3xl">
                <section class="space-y-12 max-w-3xl">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
