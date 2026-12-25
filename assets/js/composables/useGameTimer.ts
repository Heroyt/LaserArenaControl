import { useLacEvents } from '@/composables/useLacEvents';
import { request } from '@/utils/http';
import { onScopeDispose, ref, shallowRef } from 'vue';

/** `GET /api/game/loaded`: the part the header's clock reads. */
type LoadedGame = {
    started?: boolean;
    ended?: boolean;
    finished?: boolean;
    startTime?: number;
    gameLength?: number;
    game?: { system: string; players: Record<string, { name: string; teamNum: number }> };
};

/** The game that is loaded or running, for the idle screen. */
export type ActiveGame = NonNullable<LoadedGame['game']>;

/**
 * The seconds left of the running game (null without one; below zero once its time is up and until the game is over) and the
 * game itself. Follows the game events and asks again every 30 s, as the Latte pages do. Who shows the clock decides from
 * how many minutes on.
 */
export function useGameTimer(eventsUrl: string, offset: number) {
    const left = ref<number | null>(null);
    const active = shallowRef<ActiveGame | null>(null);
    let end = 0;

    const tick = () => {
        left.value = end ? Math.floor(end - Date.now() / 1000) : null;
    };
    const load = async () => {
        try {
            const game = await request<LoadedGame>('/api/game/loaded');
            active.value = game.ended ? null : (game.game ?? null);
            const running = game.started && !game.ended && !game.finished && game.startTime && game.gameLength;
            end = running ? game.startTime! + game.gameLength! + offset : 0;
        } catch {
            // Without a game the server answers 404.
            active.value = null;
            end = 0;
        }
        tick();
    };

    useLacEvents(eventsUrl).on(['game-started', 'game-loaded', 'game-imported'], () => void load());
    const second = window.setInterval(tick, 250);
    const reload = window.setInterval(() => void load(), 30_000);
    onScopeDispose(() => {
        window.clearInterval(second);
        window.clearInterval(reload);
    });
    void load();

    return { left, game: active };
}

/** What a clock shows of the seconds left: from `minutes` before the end, staying at zero after it; null before. */
export const clock = (left: number | null, minutes: number): number | null => (left === null || left > minutes * 60 ? null : Math.max(0, left));
