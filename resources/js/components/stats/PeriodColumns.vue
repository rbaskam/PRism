<script setup lang="ts">
import { niceCeiling, type PeriodBucket } from '@/lib/stats';
import { ChartColumn, Table2 } from 'lucide-vue-next';
import { computed, ref, useId } from 'vue';

/**
 * A column per day (or week) of the Stats page's period, stacked when there is more than one series. Pointing at a
 * column, or moving to it with the arrow keys, spells out its numbers above the chart, and the table button swaps
 * the chart for the same numbers as a table.
 */
const props = defineProps<{
    title: string;
    description?: string;
    buckets: PeriodBucket[];
    /** Bottom of the stack first. `swatch` is the series' fill, e.g. "bg-emerald-600 dark:bg-emerald-500". */
    series: { label: string; swatch: string }[];
    /** values[column][series], in the unit `format` expects. */
    values: number[][];
    format: (value: number) => string;
    /** What the first table column holds: "Day" or "Week". */
    bucketName: string;
}>();

const headingId = useId();
const showTable = ref(false);
const active = ref<number | null>(null);

const totals = computed(() => props.values.map((column) => column.reduce((sum, value) => sum + value, 0)));
const top = computed(() => niceCeiling(Math.max(0, ...totals.value)));

/** Every column on a short chart gets its date; longer ones get one every other column, or one a week. */
const tickEvery = computed(() => (props.buckets.length <= 8 ? 1 : props.buckets.length <= 14 ? 2 : 7));

function hasTick(index: number): boolean {
    return (props.buckets.length - 1 - index) % tickEvery.value === 0;
}

function describe(index: number): string {
    const column = props.values[index] ?? [];

    return props.series.length === 1
        ? props.format(column[0] ?? 0)
        : props.series.map((series, seriesIndex) => `${series.label} ${props.format(column[seriesIndex] ?? 0)}`).join(' · ');
}

const readout = computed(() => (active.value === null ? '' : `${props.buckets[active.value]?.label}: ${describe(active.value)}`));

function move(step: number): void {
    const last = props.buckets.length - 1;

    active.value = Math.min(last, Math.max(0, (active.value ?? (step > 0 ? -1 : last + 1)) + step));
}

/** The topmost segment of a stack gets the rounded end. */
function isTopSegment(columnIndex: number, seriesIndex: number): boolean {
    return props.values[columnIndex].slice(seriesIndex + 1).every((value) => value <= 0);
}
</script>

<template>
    <section class="flex min-w-0 flex-col rounded-lg border bg-card p-4 text-card-foreground shadow-xs" :aria-labelledby="headingId" data-chart>
        <div class="flex items-start justify-between gap-3">
            <div class="space-y-0.5 min-w-0">
                <h3 :id="headingId" class="text-sm font-medium">{{ title }}</h3>
                <p v-if="description" class="text-xs text-muted-foreground">{{ description }}</p>
            </div>
            <button
                type="button"
                class="inline-flex size-7 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden"
                :aria-label="showTable ? `Show ${title} as a chart` : `Show ${title} as a table`"
                :title="showTable ? 'Show as a chart' : 'Show as a table'"
                data-chart-toggle
                @click="showTable = !showTable"
            >
                <component :is="showTable ? ChartColumn : Table2" class="size-4" aria-hidden="true" />
            </button>
        </div>

        <ul v-if="series.length > 1" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground" aria-label="Legend">
            <li v-for="entry in series" :key="entry.label" class="inline-flex items-center gap-1.5">
                <span class="size-2 shrink-0 rounded-[2px]" :class="entry.swatch" aria-hidden="true" />
                {{ entry.label }}
            </li>
        </ul>

        <template v-if="!showTable">
            <!-- Two charts side by side keep their columns level when only one has a legend. -->
            <p class="mt-auto min-h-6 pt-2 text-xs leading-4 text-muted-foreground tabular-nums" aria-live="polite" data-chart-readout>
                {{ readout }}
            </p>

            <div class="mt-1 flex gap-2">
                <div
                    class="flex h-36 w-11 shrink-0 flex-col justify-between text-right text-[0.625rem] leading-none text-muted-foreground tabular-nums"
                    aria-hidden="true"
                >
                    <span>{{ format(top) }}</span>
                    <span>{{ format(0) }}</span>
                </div>

                <div class="min-w-0 flex-1">
                    <div
                        class="relative flex h-36 items-stretch rounded-sm border-b focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-card focus-visible:outline-hidden"
                        tabindex="0"
                        role="group"
                        :aria-label="`${title}, a column per ${bucketName.toLowerCase()}. Use the left and right arrow keys to read each one, or switch to the table.`"
                        @keydown.left.prevent="move(-1)"
                        @keydown.right.prevent="move(1)"
                        @keydown.home.prevent="active = 0"
                        @keydown.end.prevent="active = buckets.length - 1"
                        @blur="active = null"
                        @mouseleave="active = null"
                    >
                        <span class="pointer-events-none absolute inset-x-0 top-0 h-px bg-border/70" aria-hidden="true" />
                        <span class="pointer-events-none absolute inset-x-0 top-1/2 h-px bg-border/70" aria-hidden="true" />

                        <div
                            v-for="(bucket, columnIndex) in buckets"
                            :key="bucket.start.getTime()"
                            class="relative flex min-w-0 flex-1 justify-center rounded-t-sm"
                            :class="{ 'bg-muted/70': active === columnIndex }"
                            data-chart-column
                            @mouseenter="active = columnIndex"
                        >
                            <div class="flex h-full w-full max-w-6 flex-col-reverse gap-0.5 px-px">
                                <template v-for="(entry, seriesIndex) in series" :key="entry.label">
                                    <span
                                        v-if="values[columnIndex][seriesIndex] > 0"
                                        class="min-h-[3px] shrink-0"
                                        :class="[entry.swatch, { 'rounded-t': isTopSegment(columnIndex, seriesIndex) }]"
                                        :style="{ height: `${(values[columnIndex][seriesIndex] / top) * 100}%` }"
                                    />
                                </template>
                            </div>
                        </div>
                    </div>

                    <div class="mt-1 flex h-4" aria-hidden="true">
                        <span v-for="(bucket, columnIndex) in buckets" :key="bucket.start.getTime()" class="min-w-0 flex-1">
                            <span
                                v-if="hasTick(columnIndex)"
                                class="relative left-1/2 inline-block -translate-x-1/2 text-[0.625rem] leading-4 whitespace-nowrap text-muted-foreground"
                            >
                                {{ bucket.tick }}
                            </span>
                        </span>
                    </div>
                </div>
            </div>
        </template>

        <div v-else class="mt-3 max-h-64 overflow-auto rounded-md border">
            <table class="w-full text-xs">
                <thead class="sticky top-0 bg-card text-muted-foreground">
                    <tr class="border-b">
                        <th scope="col" class="px-3 py-1.5 text-left font-medium">{{ bucketName }}</th>
                        <th v-for="entry in series" :key="entry.label" scope="col" class="px-3 py-1.5 text-right font-medium">{{ entry.label }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="(bucket, columnIndex) in buckets" :key="bucket.start.getTime()">
                        <th scope="row" class="px-3 py-1.5 text-left font-normal whitespace-nowrap">{{ bucket.label }}</th>
                        <td v-for="(entry, seriesIndex) in series" :key="entry.label" class="px-3 py-1.5 text-right tabular-nums">
                            {{ format(values[columnIndex][seriesIndex]) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
