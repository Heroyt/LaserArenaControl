import { router } from '@inertiajs/vue3';
import { getCurrentScope, onScopeDispose, watch } from 'vue';
import type { GameExport, GameImport, GroupOption } from './types';
import type { GameForm } from './useGameForm';

/** The same key as the Latte page. */
const KEY = 'new-game-data';
/** The table of the last load, and the group seen at it since: the one LAC made for that game. */
const LOADED = `${KEY}-table`;

export interface SavedForm {
    /** Once, when the page opens: the game the server sent (`?game=`), else the form the browser saved. */
    restore(serverGame?: GameImport | null): void;
    /** A game was loaded to this table (null: to none), under this group where it is known. */
    tableLoaded(table: number | null, group: number | null): void;
    /** The tables were read: the first group to sit down at the loaded table is that load's own. */
    seen(groupAt: (table: number) => number | null): void;
    /**
     * The server made the group of a `new-custom` load that was sent with the name `sent`: the form that still waits
     * for it chooses it, the saved one and that of a page opened again meanwhile too.
     */
    groupMade(sent: string, group: GroupOption): void;
}

/** The forms of the pages open now: a load that answers late reaches the one the operator came back to. */
const live = new Set<SavedForm['groupMade']>();

/**
 * The server's game is in the form: `game` leaves the address and the page's props, so that neither a reload nor the
 * browser's history puts it over what was changed since.
 */
function leaveServerGame(): void {
    const url = new URL(location.href);
    url.searchParams.delete('game');
    router.replace({
        url: url.pathname + url.search + url.hash,
        props: (props) => ({ ...props, game: null }),
        preserveState: true,
        preserveScroll: true,
    });
}

/** The form survives a reload: every change of it is saved in the browser. */
export function useSavedForm(
    form: GameForm,
    storage: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> = localStorage,
    leaveGame: () => void = leaveServerGame,
): SavedForm {
    /** A full storage fails nothing around it, a load above all: only a reload will not find what was not stored. */
    function keep(key: string, value: unknown): void {
        try {
            storage.setItem(key, JSON.stringify(value));
        } catch (error) {
            console.error('The form cannot be stored', error);
        }
    }

    watch(
        () => form.watched(),
        () => keep(KEY, form.toExport()),
        { deep: true },
    );

    function loaded(): { table: number; group: number | null } | null {
        try {
            return JSON.parse(storage.getItem(LOADED) ?? 'null') as { table: number; group: number | null } | null;
        } catch (error) {
            console.error('The loaded table cannot be read', error);
            return null;
        }
    }

    function tableLoaded(table: number | null, group: number | null): void {
        if (table === null) storage.removeItem(LOADED);
        else keep(LOADED, { table, group });
    }

    function seen(groupAt: (table: number) => number | null): void {
        const last = loaded();
        if (!last || last.group !== null) return;
        const group = groupAt(last.table);
        if (group !== null) tableLoaded(last.table, group);
    }

    /** A reload keeps the table this form was loaded with, unless somebody else's group has sat down there since. */
    function ours(table: number, group: number): boolean {
        const last = loaded();
        if (last?.table !== table || (last.group !== null && last.group !== group)) return false;
        tableLoaded(table, group);
        return true;
    }

    function restore(serverGame?: GameImport | null): void {
        const saved = serverGame ? null : storage.getItem(KEY);
        if (!serverGame && saved === null) return;
        try {
            // The server's game is a finished one (its skills are ratings); the saved form holds stars.
            if (serverGame) form.import(serverGame, 'rating');
            else form.import(JSON.parse(saved!) as GameImport, 'stars', ours);
        } catch (error) {
            // Nothing half restored, and a damaged saved form (or one of another version) is forgotten.
            console.error('The game cannot be put into the form', error);
            form.clearAll();
            if (!serverGame) storage.removeItem(KEY);
            return;
        }
        if (serverGame) leaveGame();
    }

    const adopt = (sent: string, group: GroupOption) => {
        if (form.group.value === 'new-custom' && form.customGroupName.value === sent) form.groupCreated(group.id, group.name);
    };
    live.add(adopt);
    if (getCurrentScope()) onScopeDispose(() => live.delete(adopt));

    function groupMade(sent: string, group: GroupOption): void {
        for (const page of live) page(sent, group);
        let data: GameExport | null = null;
        try {
            data = JSON.parse(storage.getItem(KEY) ?? 'null') as GameExport | null;
        } catch (error) {
            // Damaged: the next page forgets it.
            console.error('The saved form cannot be read', error);
        }
        // Only the group the load was sent with: another game may be in the form by now.
        if (data?.group?.id !== -1 || data.group.name !== sent) return;
        data.group = { id: group.id, name: group.name, active: true };
        keep(KEY, data);
    }

    return { restore, tableLoaded, seen, groupMade };
}
