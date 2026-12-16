import { readonly, ref, type Ref } from 'vue';

/** How often the clock moves on. The labels it feeds change once a minute at most. */
const TICK_MS = 30_000;

const now = ref(Date.now());
let isRunning = false;

function tick(): void {
    now.value = Date.now();
}

/**
 * The current time in milliseconds, for labels such as "5 minutes ago". Every label that reads it is worked out from
 * the same moment, so two of them on one page can't disagree about how long ago something happened.
 *
 * It moves on every half minute, and as soon as the window is shown again: while the window is hidden its timers and
 * background refreshes barely run, so the page would otherwise come back showing the times it was left with.
 */
export function useClock(): Readonly<Ref<number>> {
    if (!isRunning) {
        isRunning = true;
        window.setInterval(tick, TICK_MS);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) {
                tick();
            }
        });
    }

    // A page that opens between two ticks starts from the present, not from up to half a minute ago.
    if (Date.now() - now.value > 1000) {
        tick();
    }

    return readonly(now);
}
