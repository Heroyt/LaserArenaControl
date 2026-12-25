import { useBusy } from '@/composables/useBusy';
import type { ConsoleStatus } from '@/composables/useConsoleControl';
import { useNotifications } from '@/composables/useNotifications';
import { request } from '@/utils/http';
import { getCurrentScope, onScopeDispose, readonly, shallowRef, toValue, type MaybeRefOrGetter, type Ref } from 'vue';
import type { LoadBody } from './types';
import type { GameForm } from './useGameForm';

/** `values` of the answer of `POST /api/game/load/{system}`. */
type LoadResponse = { values?: { mode?: string; group?: number | string | null; groupName?: string | null } };

/** What a load needs of `useConsoleControl`. */
export interface ConsoleCommands {
    refresh(): Promise<ConsoleStatus | null>;
    load(mode: string): Promise<boolean>;
    start(mode?: string | null): Promise<boolean>;
}

export interface GameLoadOptions {
    systemId: MaybeRefOrGetter<number>;
    form: Pick<GameForm, 'validate' | 'toLoadBody' | 'toExport' | 'group' | 'groupCreated'>;
    /** Null without the feature `control`: Load only writes the game file and Start does nothing. */
    control: ConsoleCommands | null;
    /** The feature `preparedGames`: what goes to the vests is kept as "last loaded". */
    keepLoaded?: boolean;
    /** After it was kept. */
    onKept?: () => void;
}

export interface GameLoad {
    /** A load or start is on its way; another one is ignored. */
    loading: Readonly<Ref<boolean>>;
    /** True when the game is on the vests (and in the console). */
    load(): Promise<boolean>;
    /** Starts the armed game; a console standing by loads the form first. */
    start(): Promise<boolean>;
}

/** The Load and Start buttons: the form to LAC, then the command to the console. */
export function useGameLoad({ systemId, form, control, keepLoaded = false, onKept }: GameLoadOptions): GameLoad {
    const busy = useBusy();
    const loading = shallowRef(false);
    // A page that was left no longer owns the form; the operator's load still reaches the console.
    let left = false;
    if (getCurrentScope()) onScopeDispose(() => (left = true));

    async function send(action: LoadBody['action'], command: ((mode: string) => Promise<boolean>) | null): Promise<boolean> {
        const system = toValue(systemId);
        const body = form.toLoadBody(action);
        if (keepLoaded) {
            // Not awaited: keeping the game never delays it.
            request('/prepared/loaded', { method: 'POST', body: { ...form.toExport(), system } })
                .then(onKept)
                .catch((error: unknown) => useNotifications().notifyError(error));
        }
        try {
            const { values } = await request<LoadResponse>(`/api/game/load/${system}`, { method: 'POST', body });
            if (!values?.mode) return false;
            // The new group exists now: the next load must not make another one.
            if (!left && typeof values.group === 'number' && form.group.value === 'new-custom') {
                form.groupCreated(values.group, values.groupName ?? '');
            }
            return command ? await command(values.mode) : true;
        } catch (error) {
            useNotifications().notifyError(error);
            return false;
        }
    }

    /** One load or start at a time. */
    async function once(task: () => Promise<boolean>): Promise<boolean> {
        if (loading.value) return false;
        loading.value = true;
        try {
            return await task();
        } finally {
            loading.value = false;
        }
    }

    return {
        loading: readonly(loading),
        load: () =>
            once(async () => {
                if (!form.validate()) return false;
                return busy.run(() => send('load', control && ((mode) => control.load(mode))), 'full');
            }),
        start: () =>
            once(async () => {
                if (!control) return false;
                const status = await control.refresh();
                if (status === 'ARMED') return control.start(null);
                // Only a console standing by is given the form, so only then is it checked.
                if (status !== 'STANDBY' || !form.validate()) return false;
                return busy.run(() => send('start', (mode) => control.start(mode)), 'full');
            }),
    };
}
