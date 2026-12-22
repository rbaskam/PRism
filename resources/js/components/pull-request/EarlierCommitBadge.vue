<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { GitCommitHorizontal } from 'lucide-vue-next';

/** Warns that the lines a comment or question is about come from an earlier commit, so they may read differently now. */
withDefaults(defineProps<{ label?: string }>(), { label: 'written on an earlier commit' });
</script>

<template>
    <Badge variant="warning" class="px-1.5 text-[0.625rem]" title="The code may have changed since">
        <GitCommitHorizontal />
        {{ label }}
    </Badge>
</template>
