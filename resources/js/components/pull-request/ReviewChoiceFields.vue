<script setup lang="ts">
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Switch } from '@/components/ui/switch';
import { efforts } from '@/lib/claude';
import type { ClaudeEffort, SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';
import { computed, useId } from 'vue';
import { formatCost, type ReviewChoices } from './utils';

/** How hard Claude thinks in the review about to start, and whether it has several agents do it. */
const choices = defineModel<ReviewChoices>({ required: true });

const effortId = useId();
const ultracodeId = useId();

const maximumSpend = computed(() => usePage<SharedData>().props.claude.max_budget_usd);
</script>

<template>
    <div class="divide-y rounded-lg border" data-review-choices>
        <div class="flex items-start justify-between gap-4 p-3">
            <div class="grid min-w-0 gap-1">
                <Label :for="effortId">Effort</Label>
                <p class="text-xs text-muted-foreground">
                    How hard Claude thinks. More effort can find more, but takes longer and uses more of your Claude plan or budget.
                </p>
            </div>
            <NativeSelect
                :id="effortId"
                :model-value="choices.effort"
                class="w-44 shrink-0"
                @update:model-value="(effort) => (choices = { ...choices, effort: effort as ClaudeEffort })"
            >
                <option v-for="effort in efforts" :key="effort.value" :value="effort.value">{{ effort.label }}</option>
            </NativeSelect>
        </div>

        <div class="flex items-start justify-between gap-4 p-3">
            <div class="grid min-w-0 gap-1">
                <Label :for="ultracodeId" class="cursor-pointer">Ultracode</Label>
                <p class="text-xs text-muted-foreground">
                    Several agents review from different angles and check each other's findings. It takes several times as long, and uses many times
                    more of your Claude plan or budget.
                </p>
                <p
                    v-if="choices.ultracode && maximumSpend !== null"
                    class="flex items-start gap-1.5 text-xs text-amber-700 dark:text-amber-400"
                    role="status"
                >
                    <AlertTriangle class="mt-px size-3.5 shrink-0" />
                    Claude stops without any findings once a review has cost {{ formatCost(maximumSpend) }}, your maximum in Settings → Claude. With
                    ultracode it gets there much sooner.
                </p>
            </div>
            <Switch
                :id="ultracodeId"
                :checked="choices.ultracode"
                class="mt-0.5"
                @update:checked="(ultracode: boolean) => (choices = { ...choices, ultracode })"
            />
        </div>
    </div>
</template>
