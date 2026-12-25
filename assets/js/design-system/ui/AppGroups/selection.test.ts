import { describe, expect, it } from 'vitest';
import type { GroupSummary } from '../gameTypes';
import { groupSelection, teamTick, tickedPlayers } from './selection';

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
    it('ticks as many as there are vests, from the top', () => {
        expect([...tickedPlayers(group.players, 2, new Map())]).toEqual(['A', 'B']);
    });

    it('keeps an unticked player unticked and fills the vest with the next', () => {
        expect([...tickedPlayers(group.players, 2, new Map([['A', false]]))]).toEqual(['B', 'C']);
    });

    it('keeps what was ticked beyond the vests', () => {
        const chosen = new Map([
            ['C', true],
            ['D', true],
        ]);
        expect([...tickedPlayers(group.players, 1, chosen)].sort()).toEqual(['C', 'D']);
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
