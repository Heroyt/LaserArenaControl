import { readonly, shallowReactive } from 'vue';

export type BusyKind = 'small' | 'full';

/** After the last task of a kind: a mark of success or failure shows for this long. */
export const RESULT_MS = 1200;

// Module state: the loading indicator of the application, shared by every caller and shown by the layout.
const state = shallowReactive({ small: 0, full: 0, result: null as { kind: BusyKind; success: boolean } | null });
let resultTimer: ReturnType<typeof setTimeout> | undefined;

export function useBusy() {
    /** Runs the task with the indicator on; a rejected task, or one resolving to `false`, ends with the failure mark. */
    async function run<T>(task: () => Promise<T>, kind: BusyKind = 'small'): Promise<T> {
        clearTimeout(resultTimer);
        state.result = null;
        state[kind]++;
        let success = false;
        try {
            const result = await task();
            success = result !== false;
            return result;
        } finally {
            state[kind]--;
            if (state[kind] === 0) {
                state.result = { kind, success };
                resultTimer = setTimeout(() => (state.result = null), RESULT_MS);
            }
        }
    }

    return { state: readonly(state), run };
}
