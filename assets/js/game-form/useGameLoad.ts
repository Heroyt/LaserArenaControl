import { useBusy } from '@/composables/useBusy';
import { useNotifications } from '@/composables/useNotifications';
import { request } from '@/utils/http';
import { readonly, shallowRef, type Ref } from 'vue';
import type { LoadBody } from './types';
import type { GameForm } from './useGameForm';
import type { SavedForm } from './useSavedForm';

/** `values` of the answer of `POST /api/game/load/{system}`. */
type LoadResponse = { values?: { mode?: string; group?: number | string | null; groupName?: string | null } };

/** What a load needs of `useConsoleControl`. */
export interface ConsoleCommands {
    load(mode: string): Promise<boolean>;
    /** An armed console starts at once; one standing by is given what `mode()` loads. */
    start(mode: () => Promise<string | null>): Promise<boolean>;
}

export interface GameLoadOptions {
    /** The page's system: another one is another page. */
    systemId: number;
    form: Pick<GameForm, 'validate' | 'toLoadBody' | 'toExport' | 'group' | 'customGroupName' | 'tableId'>;
    /** Null without the feature `control`: Load only writes the game file and Start does nothing. */
    control: ConsoleCommands | null;
    saved: Pick<SavedForm, 'groupMade' | 'tableLoaded'>;
    /** The feature `preparedGames`: what goes to the vests is kept as "last loaded". */
    keepLoaded?: boolean;
    /** After it was kept. */
    onKept?: () => void;
}

/** Why a load that LAC accepted did not reach the console: the page shows it. */
export type LoadFailure = 'mode-without-load-name';

export interface GameLoad {
    /** A game is on its way to LAC; another load is ignored. Start does not wait for it on an armed console. */
    loading: Readonly<Ref<boolean>>;
    /** Of the last load or start. */
    failure: Readonly<Ref<LoadFailure | null>>;
    /** True when the game is on the vests (and in the console). */
    load(): Promise<boolean>;
    /** Starts the armed game; a console standing by loads the form first. */
    start(): Promise<boolean>;
}

/** The Load and Start buttons: the form to LAC, then the command to the console. */
export function useGameLoad({ systemId, form, control, saved, keepLoaded = false, onKept }: GameLoadOptions): GameLoad {
    const busy = useBusy();
    const loading = shallowRef(false);
    const failure = shallowRef<LoadFailure | null>(null);
    let starting = false;

    /**
     * The form to LAC. Leaving the page stops nothing: the operator's load still reaches the console.
     *
     * @returns The mode the console is to load, empty when the mode has no load name; null when LAC did not load.
     */
    async function send(action: LoadBody['action']): Promise<string | null> {
        const body = form.toLoadBody(action);
        const newGroup = form.group.value === 'new-custom' ? form.customGroupName.value : null;
        if (keepLoaded) {
            // Not awaited: keeping the game never delays it.
            request('/prepared/loaded', { method: 'POST', body: { ...form.toExport(), system: systemId } })
                .then(onKept)
                .catch((error: unknown) => useNotifications().notifyError(error));
        }
        const table = form.tableId.value;
        const chosen = typeof form.group.value === 'number' ? form.group.value : null;
        try {
            const { values } = await request<LoadResponse>(`/api/game/load/${systemId}`, { method: 'POST', body });
            // The new group exists now: the next load must not make another one.
            if (newGroup !== null && typeof values?.group === 'number') {
                saved.groupMade(newGroup, { id: values.group, name: values.groupName ?? newGroup });
            }
            saved.tableLoaded(table, typeof values?.group === 'number' ? values.group : chosen);
            return values?.mode ?? '';
        } catch (error) {
            useNotifications().notifyError(error);
            return null;
        }
    }

    /** A console is told a style by its name: without one there is nothing to tell it. */
    function style(mode: string | null): string | null {
        if (mode === '') failure.value = 'mode-without-load-name';
        return mode || null;
    }

    async function onItsWay<T>(task: () => Promise<T>): Promise<T> {
        loading.value = true;
        try {
            return await busy.run(task, 'full');
        } finally {
            loading.value = false;
        }
    }

    async function load(): Promise<boolean> {
        if (loading.value || starting) return false;
        failure.value = null;
        if (!form.validate()) return false;
        // The page is covered only while the game file is written: the console answers in its own time, under the small
        // indicator, and the staff types the next names meanwhile. A second Load waits for it all the same.
        loading.value = true;
        try {
            const mode = await busy.run(async () => (await send('load')) ?? false, 'full');
            if (mode === false) return false;
            // Without the console the game file is all there is to do.
            if (!control) return true;
            const name = style(mode);
            return name === null ? false : await control.load(name);
        } finally {
            loading.value = false;
        }
    }

    async function start(): Promise<boolean> {
        if (!control || starting) return false;
        failure.value = null;
        starting = true;
        try {
            // Only a console standing by is given the form, so only then is it checked.
            return await control.start(async () => {
                if (loading.value || !form.validate()) return null;
                const mode = await onItsWay(async () => (await send('start')) ?? false);
                return style(mode === false ? null : mode);
            });
        } finally {
            starting = false;
        }
    }

    return { loading: readonly(loading), failure: readonly(failure), load, start };
}
