/** Prepared games: the ones the staff and the tablets saved, and the last one loaded on the vests. */
import { useBusy } from '@/composables/useBusy';
import { useNotifications } from '@/composables/useNotifications';
import type { PreparedGame, PreparedGameType, TeamKey } from '@/design-system';
import type { GameExport, GameImport, ImportedPlayer } from '@/game-form/types';
import { request } from '@/utils/http';
import { computed, shallowRef, watch, type Ref } from 'vue';

/** A player as the prepared games keep them: the export names the team twice. */
type StoredPlayer = ImportedPlayer & { teamNum?: number | null };

/** `GET /prepared` (PreparedGameDto). */
interface StoredGame {
    id_game: number;
    type: PreparedGameType;
    data: Omit<GameImport, 'players'> & { players: Record<string, StoredPlayer> | StoredPlayer[] };
}

/**
 * @param open The drawer is open: the list is read each time it opens (tablets send games without a word).
 */
export function usePreparedGames(systemId: number, open: Readonly<Ref<boolean>>) {
    const busy = useBusy();
    const stored = shallowRef<readonly StoredGame[]>([]);
    let reads = 0;

    async function load(): Promise<void> {
        const number = ++reads;
        try {
            const games = await request<StoredGame[]>('/prepared');
            if (number === reads) stored.value = games;
        } catch (error) {
            useNotifications().notifyError(error);
        }
    }
    watch(open, (value) => value && void load());

    async function change(url: string, method: 'POST' | 'DELETE', body?: Record<string, unknown>): Promise<void> {
        await busy.run(async () => {
            try {
                await request(url, { method, body });
            } catch (error) {
                useNotifications().notifyError(error);
                return false;
            }
            await load();
            return true;
        }, 'full');
    }

    const games = computed<PreparedGame[]>(() =>
        stored.value.map(({ id_game, type, data }) => ({
            id: id_game,
            type,
            modeName: data.mode?.name ?? '',
            groupName: data.group?.name ?? null,
            players: Object.values(data.players).map((player) => ({
                name: player.name,
                team: (player.teamNum ?? player.color ?? null) as TeamKey | null,
            })),
        })),
    );

    return {
        games,
        /** After a change made elsewhere on the page; only an open drawer needs to show it. */
        refresh: () => (open.value ? load() : Promise.resolve()),
        data: (id: number): GameImport | undefined => stored.value.find((game) => game.id_game === id)?.data,
        prepare: (game: GameExport) => change('/prepared', 'POST', { ...game, system: systemId }),
        // `DELETE /prepared/{id}` answers 405 (the route's own path): the POST is the way the server takes it.
        remove: (id: number) => change(`/prepared/${id}/delete`, 'POST'),
        removeAll: () => change('/prepared', 'DELETE'),
    };
}
