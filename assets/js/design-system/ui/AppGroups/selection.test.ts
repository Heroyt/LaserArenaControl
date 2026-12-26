import { describe, expect, it } from 'vitest';
import type { GroupSummary } from '../gameTypes';
import { groupSelection, teamTick, tickArrivals } from './selection';

const members = (names: string) => names.split(' ').map((name, i) => ({ key: name, name, skill: 100 + i, vest: i + 1 }));
const group: GroupSummary = {
    id: 7,
    name: 'Zkouška',
    players: members('A B C D'),
    teams: [
        { key: '1', name: 'Red', color: 0, players: members('A B') },
        { key: '2', name: 'Blue', color: 2, players: members('C D') },
    ],
};

describe('the ticked players of a group', () => {
    const ticked = (ticks: ReadonlyMap<string, boolean>) => [...ticks].filter(([, on]) => on).map(([key]) => key);

    it('ticks as many as there are vests, from the top, when the group arrives', () => {
        expect(ticked(tickArrivals(group.players, 2, new Map()))).toEqual(['A', 'B']);
    });

    it('leaves the others as they are when one is unticked or ticked by hand', () => {
        const ticks = tickArrivals(group.players, 2, new Map()).set('A', false).set('C', true).set('D', true);
        expect(ticked(tickArrivals(group.players, 2, ticks))).toEqual(['B', 'C', 'D']);
    });

    it('ticks a player who came since only while a vest is left', () => {
        const ticks = tickArrivals(group.players.slice(0, 2), 3, new Map());
        expect(ticked(tickArrivals(group.players, 3, ticks))).toEqual(['A', 'B', 'C']);
    });

    it('sends the teams only from the teams view, each with its players', () => {
        expect(groupSelection(group, 'players', new Set(['D', 'A'])).players).toEqual([
            { name: 'A', skill: 100, vest: 1 },
            { name: 'D', skill: 103, vest: 4 },
        ]);
        const ticked = new Set([teamTick('2', 'D'), teamTick('1', 'A')]);
        expect(groupSelection(group, 'teams', ticked).players).toEqual([
            { name: 'A', skill: 100, vest: 1, team: { color: 0, name: 'Red' } },
            { name: 'D', skill: 101, vest: 2, team: { color: 2, name: 'Blue' } },
        ]);
    });
});
