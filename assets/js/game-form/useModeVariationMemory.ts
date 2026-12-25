import { reactive } from 'vue';
import type { GameMode } from './types';

/** The same key and shape as the Latte pages: `{[modeId]: {[variationId]: suffix}}`. */
const KEY = 'modeVariationMemory';

type Values = Record<string, string>;

export interface ModeVariationMemory {
    /** For watching: everything remembered. */
    readonly memory: Readonly<Record<string, Values>>;
    /** What is remembered for a mode, with variations it no longer has; undefined for a mode never shown. */
    valuesFor(modeId: number): Values | undefined;
    /** Chooses the default for every variation of the mode that has no value it offers. */
    ensure(mode: GameMode): void;
    /** The chosen suffix of each variation the mode has now. */
    chosen(mode: GameMode): Values;
    set(modeId: number, variationId: number | string, suffix: string): void;
    /** The choices a game was played with replace what is remembered; undefined forgets the mode. */
    replace(modeId: number, values: Values | unknown[] | undefined): void;
}

/** The variations last chosen for each game mode, kept in the browser. */
export function useModeVariationMemory(storage: Pick<Storage, 'getItem' | 'setItem'> = localStorage): ModeVariationMemory {
    const memory = reactive<Record<string, Values>>(read(storage.getItem(KEY)));
    const persist = () => storage.setItem(KEY, JSON.stringify(memory));

    const valuesFor = (modeId: number): Values | undefined => memory[modeId];

    function ensure(mode: GameMode): void {
        const values = mode.variations.length > 0 ? (memory[mode.id] ??= {}) : memory[mode.id];
        if (!values) return;
        for (const id of Object.keys(values)) {
            if (!mode.variations.some((variation) => String(variation.id) === id)) delete values[id];
        }
        for (const variation of mode.variations) {
            const chosen = values[variation.id];
            if (chosen === undefined || !variation.values.some((value) => value.suffix === chosen)) {
                values[variation.id] = variation.values[0]?.suffix ?? '';
            }
        }
        persist();
    }

    function chosen(mode: GameMode): Values {
        const values = memory[mode.id];
        const result: Values = {};
        for (const variation of mode.variations) result[variation.id] = values?.[variation.id] ?? variation.values[0]?.suffix ?? '';
        return result;
    }

    function set(modeId: number, variationId: number | string, suffix: string): void {
        (memory[modeId] ??= {})[variationId] = suffix;
        persist();
    }

    function replace(modeId: number, values: Values | unknown[] | undefined): void {
        if (values === undefined) delete memory[modeId];
        else memory[modeId] = choices(values);
        persist();
    }

    return { memory, valuesFor, ensure, chosen, set, replace };
}

/**
 * The chosen suffixes by variation id. PHP writes no choices as an empty list, and the old page put its choices into
 * that list: `[null, "-BM", null, "-L5"]`.
 */
const choices = (values: object): Values =>
    Object.fromEntries(Object.entries(values).filter((entry): entry is [string, string] => typeof entry[1] === 'string'));

function read(saved: string | null): Record<string, Values> {
    if (saved === null) return {};
    try {
        const modes = (JSON.parse(saved) as Record<string, object> | null) ?? {};
        return Object.fromEntries(Object.entries(modes).map(([mode, values]) => [mode, choices(values ?? {})]));
    } catch (error) {
        console.error('The remembered variations are damaged', error);
        return {};
    }
}
