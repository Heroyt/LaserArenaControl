import { watch } from 'vue';
import type { GameImport } from './types';
import type { GameForm } from './useGameForm';

export interface SavedForm {
    /** Once, when the page opens: the game the server sent (`?game=`), else the form the browser saved. */
    restore(serverGame?: GameImport | null): void;
    save(): void;
}

/** The form survives a reload: every change of it is saved in the browser, under the Latte page's key. */
export function useSavedForm(
    form: GameForm,
    storage: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> = localStorage,
    key = 'new-game-data',
): SavedForm {
    const save = () => storage.setItem(key, JSON.stringify(form.toExport()));
    watch(() => form.watched(), save, { deep: true });

    function restore(serverGame?: GameImport | null): void {
        const saved = serverGame ? null : storage.getItem(key);
        if (!serverGame && saved === null) return;
        try {
            // The server's game is a finished one (its skills are ratings); the saved form holds stars.
            if (serverGame) form.import(serverGame, 'rating');
            else form.import(JSON.parse(saved!) as GameImport, 'stars');
        } catch (error) {
            // Nothing half restored, and a damaged saved form (or one of another version) is forgotten.
            console.error('The game cannot be put into the form', error);
            form.clearAll();
            if (!serverGame) storage.removeItem(key);
        }
    }

    return { restore, save };
}
