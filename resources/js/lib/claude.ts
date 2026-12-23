import type { ClaudeEffort } from '@/types';

/** How hard Claude thinks, by the names Claude Code uses, so they match what people know from its own /effort. */
export const efforts: { value: ClaudeEffort; label: string }[] = [
    { value: 'low', label: 'Low' },
    { value: 'medium', label: 'Medium' },
    { value: 'high', label: 'High' },
    { value: 'xhigh', label: 'Extra high (xhigh)' },
    { value: 'max', label: 'Max' },
];

/** What Claude works at until the user chooses another level (ClaudeEffort::DEFAULT in PHP). */
export const DEFAULT_EFFORT: ClaudeEffort = 'medium';

interface ModelOption {
    value: string;
    label: string;
}

/** Names that move on to a new version when Claude Code does. */
export const latestModels: ModelOption[] = [
    { value: 'opus', label: 'Latest Opus' },
    { value: 'sonnet', label: 'Latest Sonnet' },
    { value: 'haiku', label: 'Latest Haiku' },
    { value: 'fable', label: 'Latest Fable' },
];

/** Names that stay on one version. Claude Code can't list the models it knows, so new ones are added here. */
export const modelVersions: ModelOption[] = [
    { value: 'claude-opus-5-6', label: 'Opus 5.6' },
    { value: 'claude-sonnet-5-6', label: 'Sonnet 5.6' },
    { value: 'claude-haiku-5-5', label: 'Haiku 5.5' },
    { value: 'claude-fable-5-2', label: 'Fable 5.2' },
];

/** Whether the model can be picked from the list; an empty name is Claude Code's own default. */
export function isListedModel(model: string): boolean {
    return model === '' || [...latestModels, ...modelVersions].some((option) => option.value === model);
}
