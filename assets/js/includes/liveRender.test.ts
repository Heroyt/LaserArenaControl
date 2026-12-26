// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { LivePlayer, LiveView } from './liveFeed';
import { renderRanking } from './liveRender';

const player = (vest: number, power: LivePlayer['power'] = null): LivePlayer => ({
    vest,
    team: 0,
    name: `P${vest}`,
    code: null,
    position: vest,
    score: 0,
    hits: 0,
    deaths: 0,
    ownHits: 0,
    streak: 0,
    bestStreak: 0,
    power,
});

const view = (...players: LivePlayer[]): LiveView =>
    ({ systemId: 1, systemType: 'evo6', run: 'run', gameSeq: 1, hidden: false, teams: [], players }) as unknown as LiveView;

const stealth = (left: number | null = null): LivePlayer['power'] => ({ type: 'stealth', since: '12:00:00', left });

describe('the moving border of a stealth row', () => {
    let list: HTMLElement;
    const render = (...players: LivePlayer[]) => renderRanking(list, view(...players), {}, { gate: true });
    const row = (name: string) => [...list.children].find((child) => child.querySelector('.live-rank-name')!.textContent === name)!;
    const edges = (name: string) => [...row(name).querySelectorAll('.live-rank-glow > i')];

    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('matchMedia', () => ({ matches: false }));
        list = document.body.appendChild(document.createElement('ul'));
    });
    afterEach(() => {
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    // A new or moved element would restart the CSS animation on every hit.
    it('keeps the four edges of the row in place while scores change and rows change places', () => {
        render(player(1, stealth()), player(2));
        const before = edges('P1');
        expect(before).toHaveLength(4);
        const moved = new MutationObserver(() => {});
        moved.observe(list, { childList: true });
        moved.observe(row('P1'), { childList: true });
        moved.observe(row('P1').querySelector('.live-rank-glow')!, { childList: true });

        render(player(2), { ...player(1, stealth()), score: 100, hits: 1 });

        expect(moved.takeRecords()).toHaveLength(0);
        edges('P1').forEach((edge, i) => expect(edge).toBe(before[i]));
        expect(edges('P2')).toHaveLength(0);
    });

    it('removes them when the power ends, by a new view or by its own time', () => {
        render(player(1, stealth()), player(2, stealth(5)));
        render(player(1), player(2, stealth(5)));
        expect(edges('P1')).toHaveLength(0);

        vi.advanceTimersByTime(5000);
        expect(edges('P2')).toHaveLength(0);
    });

    it('leaves the other powers as they are', () => {
        render(player(1, stealth()), player(2));
        render(player(1, { type: 'spy', since: '12:00:01', left: null }), player(2, { type: 'shield', since: '12:00:01', left: null }));
        expect(edges('P1')).toHaveLength(0);
        expect(edges('P2')).toHaveLength(0);
    });
});
