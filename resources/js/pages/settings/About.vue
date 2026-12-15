<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import ExternalLink from '@/components/ExternalLink.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import MarkdownText from '@/components/pull-request/MarkdownText.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useExternalLink } from '@/composables/useExternalLink';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { timeAgo } from '@/lib/pull-requests';
import { cn } from '@/lib/utils';
import type { AppRelease, BreadcrumbItem, ChangelogVersion, SharedData } from '@/types';
import { Head, router, usePage, usePoll } from '@inertiajs/vue3';
import {
    ArrowUpCircle,
    Bug,
    CheckCircle2,
    ChevronRight,
    CircleHelp,
    Download,
    ExternalLink as ExternalLinkIcon,
    Github,
    Loader2,
    RefreshCw,
    RotateCw,
    Tag,
    TriangleAlert,
} from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps<{
    currentVersion: string;
    latestRelease: AppRelease | null;
    updateAvailable: boolean;
    /** Whether this copy of the app can download and install new versions by itself. */
    installsUpdates: boolean;
    /** Whether it downloads a new version as soon as it finds one, or waits for the user to start the download. */
    downloadsAutomatically: boolean;
    /** Whether the new version is downloading right now. */
    downloading: boolean;
    checkedAt: string | null;
    repositoryUrl: string;
    /** Released versions from CHANGELOG.md, newest first. */
    releases: ChangelogVersion[];
    unreleased: string | null;
}>();

const page = usePage<SharedData>();
const { openExternal } = useExternalLink();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'About', href: route('settings.about') }];

/** The newest releases start expanded; older ones are collapsed. */
const EXPANDED_RELEASES = 3;

const checking = ref(false);
const installing = ref(false);
const startingDownload = ref(false);
const savingAutomatic = ref(false);
const expandedVersions = ref<Set<string>>(new Set(props.releases.slice(0, EXPANDED_RELEASES).map((release) => release.version)));

/** The newer version this copy has finished downloading. It comes with every page, so it stays fresh while this one is open. */
const readyVersion = computed(() => page.props.updateReady);

/**
 * The GitHub release for the version the update panel is about. The app can have downloaded a version before its
 * own check of GitHub has seen that release.
 */
const newRelease = computed<AppRelease | null>(() => {
    if (!props.latestRelease) {
        return null;
    }

    if (readyVersion.value) {
        return props.latestRelease.version === readyVersion.value ? props.latestRelease : null;
    }

    return props.updateAvailable ? props.latestRelease : null;
});

const newVersion = computed(() => readyVersion.value ?? newRelease.value?.version ?? null);
const newReleaseUrl = computed(() => newRelease.value?.url ?? `${props.repositoryUrl}/releases/tag/v${newVersion.value}`);
const tasksRunning = computed(() => page.props.claudeActivity.running.length);

/** What the update panel says about the new version. */
const newVersionStatus = computed(() => {
    if (readyVersion.value) {
        return 'ready to install';
    }

    return props.installsUpdates && props.downloading ? 'downloading' : 'available';
});

const updatesDescription = computed(() => {
    if (!props.installsUpdates) {
        return `${page.props.name} checks its GitHub releases for new versions.`;
    }

    return props.downloadsAutomatically
        ? `${page.props.name} checks its GitHub releases for new versions, downloads them and installs them when you restart or quit.`
        : `${page.props.name} checks its GitHub releases for new versions and tells you when one is out.`;
});

/*
 * While a new version is downloading, ask more often than the rest of the app does, so the page says when it is ready
 * (or that the download stopped) without a reload.
 */
const waitingForDownload = computed(() => props.installsUpdates && props.downloading && !readyVersion.value);
const downloadPoll = usePoll(5000, { only: ['downloading', 'updateReady'] }, { autoStart: false });

onMounted(() => {
    watch(waitingForDownload, (waiting) => (waiting ? downloadPoll.start() : downloadPoll.stop()), { immediate: true });
});

const hasUnreleasedNotes = computed(() => Boolean(props.unreleased && /^\s*[-*] \S/m.test(props.unreleased)));

const links = computed(() => [
    { label: 'GitHub repository', href: props.repositoryUrl, icon: Github },
    { label: 'Report an issue', href: `${props.repositoryUrl}/issues/new`, icon: Bug },
    { label: 'Releases', href: `${props.repositoryUrl}/releases`, icon: Tag },
]);

function formatDate(date: string | null): string {
    if (!date) {
        return '';
    }

    return new Date(date.length === 10 ? `${date}T00:00:00` : date).toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

function isExpanded(version: string): boolean {
    return expandedVersions.value.has(version);
}

function setExpanded(version: string, expanded: boolean): void {
    const versions = new Set(expandedVersions.value);

    if (expanded) {
        versions.add(version);
    } else {
        versions.delete(version);
    }

    expandedVersions.value = versions;
}

function restartAndInstall(): void {
    router.post(
        route('updates.install'),
        {},
        {
            preserveScroll: true,
            onStart: () => (installing.value = true),
            onFinish: () => (installing.value = false),
        },
    );
}

function downloadAndInstall(): void {
    router.post(
        route('updates.download'),
        {},
        {
            preserveScroll: true,
            onStart: () => (startingDownload.value = true),
            onFinish: () => (startingDownload.value = false),
        },
    );
}

function setDownloadsAutomatically(automatic: boolean): void {
    router.put(
        route('updates.automatic'),
        { automatic },
        {
            preserveScroll: true,
            onStart: () => (savingAutomatic.value = true),
            onFinish: () => (savingAutomatic.value = false),
        },
    );
}

function checkForUpdates(): void {
    router.post(
        route('updates.check'),
        {},
        {
            preserveScroll: true,
            onStart: () => (checking.value = true),
            onFinish: () => (checking.value = false),
        },
    );
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="About" />

        <SettingsLayout>
            <div class="space-y-6">
                <div class="flex items-center gap-4">
                    <AppLogoIcon class="size-16 shrink-0" />
                    <div class="space-y-1 min-w-0">
                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <h3 class="text-2xl font-semibold tracking-tight">{{ page.props.name }}</h3>
                            <span class="font-mono text-sm text-muted-foreground">Version {{ currentVersion }}</span>
                        </div>
                        <p class="text-sm text-muted-foreground">Review pull requests across all your GitHub repositories with Claude Code.</p>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Button v-for="link in links" :key="link.label" variant="outline" size="sm" as-child>
                        <ExternalLink :href="link.href">
                            <component :is="link.icon" />
                            {{ link.label }}
                        </ExternalLink>
                    </Button>
                </div>

                <p class="text-xs text-muted-foreground">Free to use and modify. MIT licence with the Commons Clause: it may not be sold.</p>
            </div>

            <div class="space-y-6">
                <HeadingSmall title="Updates" :description="updatesDescription" />

                <div
                    v-if="newVersion"
                    class="space-y-4 rounded-lg border border-emerald-300 bg-emerald-50/60 p-4 dark:border-emerald-500/30 dark:bg-emerald-500/10"
                >
                    <div class="flex items-start gap-3">
                        <ArrowUpCircle class="mt-0.5 size-5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                        <div class="space-y-0.5 min-w-0 flex-1">
                            <p class="font-medium">Version {{ newVersion }} is {{ newVersionStatus }}</p>
                            <p class="text-sm text-muted-foreground">
                                <template v-if="newRelease?.name && newRelease.name.replace(/^v/, '') !== newRelease.version">
                                    {{ newRelease.name }} ·
                                </template>
                                You have {{ currentVersion }}
                                <template v-if="newRelease?.published_at"> · released {{ timeAgo(newRelease.published_at) }}</template>
                            </p>
                        </div>
                    </div>

                    <div v-if="newRelease?.notes.trim()" class="max-h-80 overflow-y-auto rounded-md border bg-background p-4">
                        <MarkdownText :text="newRelease.notes" />
                    </div>

                    <p
                        v-if="readyVersion && tasksRunning > 0"
                        class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
                    >
                        <TriangleAlert class="mt-0.5 size-4 shrink-0" />
                        <span>
                            Claude is working on {{ tasksRunning }} {{ tasksRunning === 1 ? 'task' : 'tasks' }}. Restarting stops
                            {{ tasksRunning === 1 ? 'it' : 'them' }}.
                        </span>
                    </p>

                    <div class="flex flex-wrap items-center gap-2">
                        <Button v-if="readyVersion" :disabled="installing" @click="restartAndInstall">
                            <Loader2 v-if="installing" class="animate-spin" />
                            <RotateCw v-else />
                            Restart and install
                        </Button>
                        <span
                            v-else-if="installsUpdates && downloading"
                            class="inline-flex h-9 items-center gap-2 px-1 text-sm font-medium"
                            role="status"
                        >
                            <Loader2 class="size-4 animate-spin" />
                            Downloading…
                        </span>
                        <Button v-else-if="installsUpdates && newRelease" :disabled="startingDownload" @click="downloadAndInstall">
                            <Loader2 v-if="startingDownload" class="animate-spin" />
                            <Download v-else />
                            Download and install
                        </Button>
                        <Button
                            v-if="!readyVersion && newRelease"
                            :variant="installsUpdates ? 'outline' : 'default'"
                            @click="openExternal(newRelease.download_url)"
                        >
                            <Download />
                            {{ installsUpdates ? 'Download installer' : 'Download' }}
                        </Button>
                        <Button variant="outline" @click="openExternal(newReleaseUrl)">
                            <ExternalLinkIcon />
                            View release
                        </Button>
                    </div>
                    <p v-if="readyVersion" class="text-xs text-muted-foreground">
                        {{ page.props.name }} closes, installs version {{ readyVersion }} and opens again. It is also installed when you quit. Either
                        way, your data and settings are kept.
                    </p>
                    <p v-else-if="installsUpdates && downloading" class="text-xs text-muted-foreground">
                        Carry on working: {{ page.props.name }} asks whether to restart once this version has downloaded. Your data and settings are
                        kept.
                    </p>
                    <p v-else-if="installsUpdates" class="text-xs text-muted-foreground">
                        Download and install fetches this version in the background, then asks whether to restart. To install it yourself, download
                        the installer and install it over this copy. Either way, your data and settings are kept.
                    </p>
                    <p v-else class="text-xs text-muted-foreground">Install the new version over this one; your data and settings are kept.</p>
                </div>

                <div v-else-if="!checkedAt" class="flex items-start gap-3 rounded-lg border p-4">
                    <CircleHelp class="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                    <div class="space-y-0.5">
                        <p class="font-medium">Not checked yet</p>
                        <p class="text-sm text-muted-foreground">Click Check for updates to see whether a newer version is out.</p>
                    </div>
                </div>

                <div v-else class="flex items-start gap-3 rounded-lg border p-4">
                    <CheckCircle2 class="mt-0.5 size-5 shrink-0 text-emerald-600 dark:text-emerald-500" />
                    <div class="space-y-0.5">
                        <p class="font-medium">You're up to date</p>
                        <p class="text-sm text-muted-foreground">
                            <template v-if="!latestRelease">No releases have been published yet.</template>
                            <template v-else>{{ page.props.name }} {{ currentVersion }} is the latest version.</template>
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <Button variant="outline" :disabled="checking" @click="checkForUpdates">
                        <Loader2 v-if="checking" class="animate-spin" />
                        <RefreshCw v-else />
                        Check for updates
                    </Button>
                    <span class="text-sm text-muted-foreground">
                        {{ checkedAt ? `Last checked ${timeAgo(checkedAt)}` : 'Never checked' }}
                    </span>
                </div>

                <div v-if="installsUpdates" class="flex items-start justify-between gap-4 rounded-lg border p-4">
                    <div class="flex min-w-0 flex-col gap-1">
                        <Label for="download-automatically" class="cursor-pointer">Download and install new versions automatically</Label>
                        <p class="text-sm text-muted-foreground">
                            {{ page.props.name }} downloads a new version as soon as it finds one, then asks whether to restart now or install it when
                            you quit. Turn this off to start each download yourself.
                        </p>
                    </div>
                    <Switch
                        id="download-automatically"
                        :checked="downloadsAutomatically"
                        :disabled="savingAutomatic"
                        class="mt-0.5"
                        @update:checked="setDownloadsAutomatically"
                    />
                </div>
            </div>

            <div class="space-y-6">
                <HeadingSmall title="Changelog" description="What changed in each version." />

                <div v-if="releases.length > 0 || hasUnreleasedNotes" class="divide-y rounded-lg border">
                    <Collapsible
                        v-if="hasUnreleasedNotes && unreleased"
                        :open="isExpanded('Unreleased')"
                        @update:open="(open: boolean) => setExpanded('Unreleased', open)"
                    >
                        <CollapsibleTrigger class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-muted/40">
                            <ChevronRight
                                :class="cn('size-4 shrink-0 text-muted-foreground transition-transform', isExpanded('Unreleased') && 'rotate-90')"
                            />
                            <span class="font-medium">Coming next</span>
                            <Badge variant="muted">Unreleased</Badge>
                        </CollapsibleTrigger>
                        <CollapsibleContent>
                            <div class="px-4 pb-4 pl-11">
                                <MarkdownText :text="unreleased" />
                            </div>
                        </CollapsibleContent>
                    </Collapsible>

                    <Collapsible
                        v-for="release in releases"
                        :key="release.version"
                        :open="isExpanded(release.version)"
                        @update:open="(open: boolean) => setExpanded(release.version, open)"
                    >
                        <CollapsibleTrigger class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-muted/40">
                            <ChevronRight
                                :class="cn('size-4 shrink-0 text-muted-foreground transition-transform', isExpanded(release.version) && 'rotate-90')"
                            />
                            <span class="font-mono font-medium">v{{ release.version }}</span>
                            <Badge v-if="release.version === currentVersion" variant="success">Installed</Badge>
                            <span v-if="release.date" class="ml-auto text-sm text-muted-foreground">{{ formatDate(release.date) }}</span>
                        </CollapsibleTrigger>
                        <CollapsibleContent>
                            <div class="px-4 pb-4 pl-11">
                                <MarkdownText v-if="release.notes" :text="release.notes" />
                                <p v-else class="text-sm text-muted-foreground">No notes for this version.</p>
                            </div>
                        </CollapsibleContent>
                    </Collapsible>
                </div>

                <p v-else class="rounded-lg border border-dashed p-4 text-sm text-muted-foreground">No versions have been released yet.</p>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
