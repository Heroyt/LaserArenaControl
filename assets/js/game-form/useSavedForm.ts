import { router } from '@inertiajs/vue3';
import { getCurrentScope, onScopeDispose, watch } from 'vue';
import type { GameExport, GameImport, GroupOption } from './types';
import type { GameForm } from './useGameForm';

/** The same key as the Latte page. */
const KEY = 'new-game-data';

export interface SavedForm {
    /** Once, when the page opens: the game the server sent (`?game=`), else the form the browser saved. */
    restore(serverGame?: GameImport | null): void;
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
    watch(
        () => form.watched(),
        () => storage.setItem(KEY, JSON.stringify(form.toExport())),
        { deep: true },
    );

    function restore(serverGame?: GameImport | null): void {
        const saved = serverGame ? null : storage.getItem(KEY);
        if (!serverGame && saved === null) return;
        try {
            // The server's game is a finished one (its skills are ratings); the saved form holds stars.
            if (serverGame) form.import(serverGame, 'rating');
            else form.import(JSON.parse(saved!) as GameImport, 'stars');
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
        storage.setItem(KEY, JSON.stringify(data));
    }

    return { restore, groupMade };
}
