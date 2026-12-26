import { readonly, shallowReactive } from 'vue';

export type BusyKind = 'small' | 'full';

/** After the last task of a kind: a mark of success or failure shows for this long. */
export const RESULT_MS = 1200;

// Module state: the loading indicator of the application, shared by every caller and shown by the layout. Each kind has
// its own mark: a small task that starts as the full one ends must not take its mark away.
const state = shallowReactive({ small: 0, full: 0, marks: shallowReactive<Record<BusyKind, boolean | null>>({ small: null, full: null }) });
const timers: Partial<Record<BusyKind, ReturnType<typeof setTimeout>>> = {};

export function useBusy() {
    /** Runs the task with the indicator on; a rejected task, or one resolving to `false`, ends with the failure mark. */
    async function run<T>(task: () => Promise<T>, kind: BusyKind = 'small'): Promise<T> {
        clearTimeout(timers[kind]);
        state.marks[kind] = null;
        state[kind]++;
        let success = false;
        try {
            const result = await task();
            success = result !== false;
            return result;
        } finally {
            state[kind]--;
            if (state[kind] === 0) {
                state.marks[kind] = success;
                timers[kind] = setTimeout(() => (state.marks[kind] = null), RESULT_MS);
            }
        }
    }

    return { state: readonly(state), run };
}
