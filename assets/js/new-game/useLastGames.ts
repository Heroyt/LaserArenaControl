/** "Last games": the newest finished games, read again when a result is imported. */
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import type { LastGame } from '@/design-system';
import { request } from '@/utils/http';
import { computed, shallowRef, toValue, type MaybeRefOrGetter } from 'vue';
import type { FinishedGame } from './types';

export const LAST_GAMES_URL = '/api/games?limit=10&orderBy=start&desc=true&excludeFinished=true&expand=true';

/**
 * @param labels The modes' translated names by id; a game of a mode no longer offered shows its stored name.
 */
export function useLastGames(eventsUrl: string, labels: MaybeRefOrGetter<ReadonlyMap<number, string>>) {
    const list = shallowRef<readonly FinishedGame[]>([]);
    let reads = 0;

    async function load(): Promise<void> {
        const number = ++reads;
        try {
            const games = await request<FinishedGame[]>(LAST_GAMES_URL);
            // Newest first, as the server lists them; a late answer of an older read is out of date.
            if (number === reads) list.value = games;
        } catch (error) {
            useNotifications().notifyError(error);
        }
    }

    const events = useLacEvents(eventsUrl);
    events.on('game-imported', () => void load());
    events.onReconnect(() => void load());
    void load();

    const games = computed<LastGame[]>(() =>
        list.value.map((game) => ({
            code: game.code,
            fileNumber: game.fileNumber,
            start: game.start,
            modeName: (game.mode.id ? toValue(labels).get(game.mode.id) : undefined) ?? game.mode.name,
            teamMode: game.mode.type === 'TEAM',
            playerCount: game.playerCount,
            teamCount: Object.keys(game.teams).length,
            playerNames: Object.values(game.players).map((player) => player.name),
        })),
    );

    const find = (code: string): FinishedGame | undefined => list.value.find((game) => game.code === code);

    return { games, find };
}
