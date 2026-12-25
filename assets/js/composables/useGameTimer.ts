import { useLacEvents } from '@/composables/useLacEvents';
import { request } from '@/utils/http';
import { onScopeDispose, ref } from 'vue';

/** `GET /api/game/loaded`: the part the header's clock reads. */
type LoadedGame = { started?: boolean; ended?: boolean; finished?: boolean; startTime?: number; gameLength?: number };

/**
 * The seconds left of the running game for the header's clock, or null while there is nothing to show (no game, or more time
 * left than `showAfter` minutes). Follows the game events and asks again every 30 s, as the Latte header does.
 */
export function useGameTimer(eventsUrl: string, offset: number, showAfter: number) {
    const seconds = ref<number | null>(null);
    let end = 0;

    const tick = () => {
        const left = end - Date.now() / 1000;
        seconds.value = left > 0 && left <= showAfter * 60 ? Math.floor(left) : null;
    };
    const load = async () => {
        try {
            const game = await request<LoadedGame>('/api/game/loaded');
            const running = game.started && !game.ended && !game.finished && game.startTime && game.gameLength;
            end = running ? game.startTime! + game.gameLength! + offset : 0;
        } catch {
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

    return seconds;
}
