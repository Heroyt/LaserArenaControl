import { router } from '@inertiajs/vue3';
import { watch } from 'vue';
import type { GameExport, GameImport } from './types';
import type { GameForm } from './useGameForm';

/** The same key as the Latte page. */
const KEY = 'new-game-data';

export interface SavedForm {
    /** Once, when the page opens: the game the server sent (`?game=`), else the form the browser saved. */
    restore(serverGame?: GameImport | null): void;
    /** The server made the group of a `new-custom` load: the saved form chooses it, also once the page was left. */
    groupMade(name: string, id: number): void;
}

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

    function groupMade(name: string, id: number): void {
        const saved = storage.getItem(KEY);
        if (saved === null) return;
        const data = JSON.parse(saved) as GameExport;
        // Only the group the load was sent with: another game may be in the form by now.
        if (data.group?.id !== -1 || data.group.name !== name) return;
        data.group.id = id;
        storage.setItem(KEY, JSON.stringify(data));
    }

    return { restore, groupMade };
}
