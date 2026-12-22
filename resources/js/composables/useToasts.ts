import { isDialogOpen } from '@/lib/utils';
import { ref } from 'vue';

export interface Toast {
    id: number;
    type: 'success' | 'error';
    message: string;
}

/** Shared by every page, so what became of something sent a moment ago can still be read after moving on. */
const toasts = ref<Toast[]>([]);

let nextId = 1;

/** The short messages in the corner, drawn by FlashMessages. */
export function useToasts() {
    function dismissToast(id: number): void {
        toasts.value = toasts.value.filter((toast) => toast.id !== id);
    }

    /** A dialog covers the corner, so the time a message stays only runs while none is open. */
    function showToast(type: Toast['type'], message: string): void {
        const id = nextId++;
        let secondsLeft = type === 'error' ? 8 : 4;

        toasts.value.push({ id, type, message });

        const timer = setInterval(() => {
            if (!isDialogOpen() && --secondsLeft === 0) {
                clearInterval(timer);
                dismissToast(id);
            }
        }, 1000);
    }

    /** The lock screen says nothing about the pull requests behind it. */
    function clearToasts(): void {
        toasts.value = [];
    }

    return { toasts, showToast, dismissToast, clearToasts };
}
