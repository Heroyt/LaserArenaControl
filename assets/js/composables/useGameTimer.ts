import { useLacEvents } from '@/composables/useLacEvents';
import { HttpError, request } from '@/utils/http';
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
 * game itself. Follows the game events, reads again when the events are back after a lost connection and 30 s after the last
 * read, as the Latte pages do. A read that fails leaves what is known; only "no game" (404) takes it away. Who shows the
 * clock decides from how many minutes on.
 */
export function useGameTimer(eventsUrl: string, offset: number) {
    const left = ref<number | null>(null);
    const active = shallowRef<ActiveGame | null>(null);
    let end = 0;
    let reload: number | undefined;
    let gone = false;

    const tick = () => {
        left.value = end ? Math.floor(end - Date.now() / 1000) : null;
    };
    const load = async () => {
        try {
            const game = await request<LoadedGame>('/api/game/loaded');
            active.value = game.ended ? null : (game.game ?? null);
            const running = game.started && !game.ended && !game.finished && game.startTime && game.gameLength;
            end = running ? game.startTime! + game.gameLength! + offset : 0;
        } catch (error) {
            if (error instanceof HttpError && error.status === 404) {
                active.value = null;
                end = 0;
            }
        }
        tick();
        // In case an event was missed.
        window.clearTimeout(reload);
        if (!gone) reload = window.setTimeout(() => void load(), 30_000);
    };

    const events = useLacEvents(eventsUrl);
    events.on(['game-started', 'game-loaded', 'game-imported'], () => void load());
    events.onReconnect(() => void load());
    const second = window.setInterval(tick, 250);
    onScopeDispose(() => {
        gone = true;
        window.clearInterval(second);
        window.clearTimeout(reload);
    });
    void load();

    return { left, game: active };
}

/** What a clock shows of the seconds left: from `minutes` before the end, staying at zero after it; null before. */
export const clock = (left: number | null, minutes: number): number | null => (left === null || left > minutes * 60 ? null : Math.max(0, left));
