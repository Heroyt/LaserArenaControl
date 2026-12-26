// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';

import { useGameTimer } from '@/composables/useGameTimer';
import { HttpError, request } from '@/utils/http';

const reconnected: (() => void)[] = [];
vi.mock('@/composables/useLacEvents', () => ({
    useLacEvents: () => ({ on: () => () => {}, onReconnect: (listener: () => void) => void reconnected.push(listener) }),
}));
vi.mock('@/utils/http', async (original) => ({ ...(await original()), request: vi.fn() }));

const game = { system: 'evo6', players: { '1': { name: 'Testovací hráč', teamNum: 0 } } };
const running = () => ({ started: true, startTime: Math.floor(Date.now() / 1000), gameLength: 600, game });
const server = vi.mocked(request);

function follow() {
    const scope = effectScope();
    const timer = scope.run(() => useGameTimer('http://hub', 0))!;
    return { ...timer, stop: () => scope.stop() };
}

describe('useGameTimer', () => {
    beforeEach(() => {
        vi.useFakeTimers({ now: new Date('2026-01-01T10:00:00Z') });
        reconnected.length = 0;
        server.mockReset();
    });
    afterEach(() => vi.useRealTimers());

    it('keeps the clock and the game through a failed read, and drops them when there is no game', async () => {
        server.mockImplementationOnce(async () => running());
        const timer = follow();
        await vi.advanceTimersByTimeAsync(1000);
        expect(timer.left.value).toBe(599);

        server.mockRejectedValue(new HttpError(503, 'Unavailable', '', null));
        await vi.advanceTimersByTimeAsync(30_000);
        expect(timer.left.value).toBe(569);
        server.mockRejectedValue(new TypeError('Failed to fetch'));
        await vi.advanceTimersByTimeAsync(30_000);
        expect(timer.left.value).toBe(539);
        expect(timer.game.value).toEqual(game);

        server.mockRejectedValue(new HttpError(404, 'No game found', '', null));
        await vi.advanceTimersByTimeAsync(30_000);
        expect(timer.left.value).toBeNull();
        expect(timer.game.value).toBeNull();
        timer.stop();
    });

    // What happened while the connection to the hub was down sends no event.
    it('reads the game again when the events are back', async () => {
        server.mockRejectedValueOnce(new HttpError(404, 'No game found', '', null));
        const timer = follow();
        await vi.advanceTimersByTimeAsync(1000);
        expect(timer.left.value).toBeNull();

        server.mockImplementation(async () => running());
        reconnected.forEach((listener) => listener());
        await vi.advanceTimersByTimeAsync(1000);
        expect(timer.left.value).toBe(599);
        timer.stop();
    });

    it('asks again 30 s after the last answer, and not once it is gone', async () => {
        server.mockImplementation(async () => running());
        const timer = follow();
        await vi.advanceTimersByTimeAsync(20_000);
        reconnected.forEach((listener) => listener());
        await vi.advanceTimersByTimeAsync(29_000);
        expect(server).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(2000);
        expect(server).toHaveBeenCalledTimes(3);

        timer.stop();
        await vi.advanceTimersByTimeAsync(120_000);
        expect(server).toHaveBeenCalledTimes(3);
    });
});
