/** Registered players: suggested under a name, and searched for in the dialog (this arena's and LaserLiga's). */
import { useNotifications } from '@/composables/useNotifications';
import type { PlayerRecord, SearchResult } from '@/design-system';
import { request } from '@/utils/http';
import { onScopeDispose, ref, shallowRef, watch } from 'vue';

/** The pause after typing in the dialog. */
const DIALOG_MS = 500;

const find = (path: string, search: string) => request<SearchResult[]>(`${path}?search=${encodeURIComponent(search)}`);

export function usePlayerSearch() {
    const suggestions = shallowRef<{ vest: number; players: PlayerRecord[] } | null>(null);
    let asked = 0;

    /** Under the name of a vest: this arena's players only, the newest answer wins. */
    async function suggest(vest: number, text: string): Promise<void> {
        const number = ++asked;
        let players: PlayerRecord[] = [];
        try {
            players = await find('/players/find', text);
        } catch (error) {
            useNotifications().notifyError(error);
        }
        if (number === asked) suggestions.value = { vest, players };
    }

    const open = ref(false);
    /** The vest the dialog searches for. */
    const vest = shallowRef<number | null>(null);
    const query = ref('');
    const results = shallowRef<SearchResult[]>([]);
    const loading = ref(false);
    let timer: number | undefined;
    let searches = 0;

    async function search(): Promise<void> {
        const number = ++searches;
        const text = query.value.trim();
        results.value = [];
        loading.value = text !== '';
        if (!text) return;
        const found = new Map<string, SearchResult>();
        const add = (list: SearchResult[]) => {
            if (number !== searches) return;
            for (const player of list) if (!found.has(player.code)) found.set(player.code, player);
            results.value = [...found.values()];
        };
        // Together: the arena's answer shows while LaserLiga's is awaited, and a LaserLiga out of reach is no error.
        await Promise.all([
            find('/players/find', text).then(add, (error: unknown) => number === searches && useNotifications().notifyError(error)),
            find('/players/public/find', text).then(add, (error: unknown) => console.warn('LaserLiga did not answer the search', error)),
        ]);
        if (number === searches) loading.value = false;
    }

    function start(forVest: number, name: string): void {
        window.clearTimeout(timer);
        vest.value = forVest;
        query.value = name;
        open.value = true;
        void search();
    }

    /** What is typed in the dialog. */
    function type(text: string): void {
        query.value = text;
        window.clearTimeout(timer);
        // The answer to what was typed before is not shown while the next is waited for.
        searches++;
        results.value = [];
        loading.value = text.trim() !== '';
        timer = window.setTimeout(() => void search(), DIALOG_MS);
    }
    watch(open, (value) => {
        if (value) return;
        window.clearTimeout(timer);
        searches++;
        vest.value = null;
    });
    onScopeDispose(() => window.clearTimeout(timer));

    return { suggestions, suggest, open, vest, query, results, loading, start, type };
}
