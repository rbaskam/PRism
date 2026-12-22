<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { Link } from '@inertiajs/vue3';
import { Loader2, Sparkles } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref } from 'vue';
import { questionStarters, type QuestionTarget } from './code-questions';
import { formatLineRange } from './diff';
import DiffHunk from './DiffHunk.vue';
import { isTyping } from './utils';

/**
 * Writes a question for Claude about highlighted lines, or a follow-up in an existing question thread.
 */
const props = withDefaults(
    defineProps<{
        target: QuestionTarget;
        canAsk: boolean;
        isSending: boolean;
        errors: Record<string, string>;
        variant?: 'question' | 'follow-up';
    }>(),
    {
        variant: 'question',
    },
);

const emit = defineEmits<{
    cancel: [];
    submit: [];
}>();

const prompt = defineModel<string>('prompt', { required: true });

const container = ref<HTMLElement | null>(null);

const isFollowUp = computed(() => props.variant === 'follow-up');
const firstError = computed(() => props.errors.prompt ?? Object.values(props.errors)[0]);

function focusPrompt(): void {
    nextTick(() => {
        const textarea = container.value?.querySelector('textarea');
        textarea?.focus({ preventScroll: true });
        textarea?.setSelectionRange(textarea.value.length, textarea.value.length);
    });
}

/** A follow-up's box can also be on a tab the user isn't looking at, so its thread says when to focus it. */
defineExpose({ focusPrompt });

onMounted(() => {
    if (!isFollowUp.value && !isTyping(document.activeElement)) {
        container.value?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        focusPrompt();
    }
});

function applyStarter(starter: string): void {
    prompt.value = starter;
    focusPrompt();
}

function submit(): void {
    if (props.canAsk && !props.isSending && prompt.value.trim() !== '') {
        emit('submit');
    }
}

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        submit();
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        emit('cancel');
    }
}
</script>

<template>
    <div ref="container" class="space-y-2.5">
        <template v-if="!isFollowUp">
            <div class="flex items-center gap-2 text-xs text-muted-foreground">
                <Sparkles class="size-3.5 text-violet-500" />
                <span>
                    Ask Claude about
                    <span class="font-medium text-foreground">{{ formatLineRange(target.startLine, target.endLine) }}</span>
                    {{ target.side === 'LEFT' ? '(removed code)' : '' }}
                </span>
            </div>
            <DiffHunk :hunk="target.selectedCode" :visible-lines="10" />
        </template>

        <p v-if="!canAsk" class="text-sm text-muted-foreground">
            Claude isn't connected.
            <Link :href="route('settings.claude')" class="font-medium text-foreground underline underline-offset-2">Connect Claude in Settings</Link>
            to ask about code.
        </p>

        <template v-else>
            <div v-if="!isFollowUp" class="flex flex-wrap gap-1.5">
                <button
                    v-for="starter in questionStarters"
                    :key="starter"
                    type="button"
                    class="rounded-full border bg-background px-2.5 py-0.5 text-xs text-muted-foreground transition-colors hover:border-foreground/30 hover:text-foreground"
                    :disabled="isSending"
                    @click="applyStarter(starter)"
                >
                    {{ starter }}
                </button>
            </div>

            <form class="space-y-2" @submit.prevent="submit">
                <Textarea
                    v-model="prompt"
                    :placeholder="isFollowUp ? 'Ask a follow-up…' : 'What would you like to know about these lines?'"
                    :class="isFollowUp ? 'min-h-16 text-sm' : 'min-h-20 text-sm'"
                    aria-label="Question for Claude"
                    :readonly="isSending"
                    @keydown="handleKeydown"
                />
                <InputError :message="firstError" />
                <div class="flex items-center gap-2">
                    <span class="hidden text-xs text-muted-foreground sm:inline">⌘/Ctrl + Enter to ask · Esc to cancel</span>
                    <div class="ml-auto flex items-center gap-2">
                        <Button type="button" variant="ghost" size="sm" class="h-8" @click="emit('cancel')">Cancel</Button>
                        <Button type="submit" size="sm" class="h-8" :disabled="isSending || prompt.trim() === ''">
                            <Loader2 v-if="isSending" class="animate-spin" />
                            <Sparkles v-else />
                            {{ isFollowUp ? 'Ask follow-up' : 'Ask Claude' }}
                        </Button>
                    </div>
                </div>
            </form>
        </template>
    </div>
</template>
