/** Rules of the form that no comparison with today's page pins down. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { catalog, newForm, seedRandom } from './testing/catalog';
import type { GameImport } from './types';
import { useRandomTeams } from './useRandomTeams';

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

const birthdayToday = () => {
    vi.useFakeTimers({ now: new Date('2026-12-25T12:00:00+01:00') });
    return { nickname: 'Born', code: '9-TST03', rank: 100, birthday: '2000-12-25T00:00:00+01:00' };
};

describe('rows', () => {
    it('trade their codes with each other when swapped', () => {
        const form = newForm();
        form.pickPlayer(1, { nickname: 'Alpha', code: 'a', rank: 100 });
        form.pickPlayer(2, { nickname: 'Bravo', code: 'b', rank: 200 });
        form.swap(1, 2);
        expect([form.players[1]!.code, form.players[2]!.code]).toEqual(['b', 'a']);
        form.swap(2, 3);
        expect([form.players[2]!.code, form.players[3]!.code]).toEqual(['', 'a']);
    });

    it('a birthday that came with an imported game goes with its name', () => {
        const form = newForm();
        form.import({ playerCount: 1, players: [{ vest: 1, name: 'Born', skill: 100, birthday: true }] }, 'rating');
        form.setName(1, 'Other');
        expect(form.players[1]!.birthday).toBe(false);
    });

    it('a birthday marked by hand stays, even over one that came with a player', () => {
        const form = newForm();
        form.pickPlayer(1, birthdayToday());
        form.update(1, { birthday: false });
        form.update(1, { birthday: true });
        form.setName(1, 'Born!');
        expect(form.players[1]!.birthday).toBe(true);
    });

    it('the birthday of one registered player does not stay for the next one picked', () => {
        const form = newForm();
        form.pickPlayer(1, birthdayToday());
        form.pickPlayer(1, { nickname: 'Unknown date', code: 'u', rank: 100 });
        expect(form.players[1]!.birthday).toBe(false);
    });

    it('stars that came with a saved game survive picking a player', () => {
        const form = newForm();
        form.import({ playerCount: 1, players: [{ vest: 1, name: 'Saved', skill: 3, code: 's' }] }, 'stars');
        form.pickPlayer(2, { nickname: 'Alpha', code: 'a', rank: 500 });
        expect(form.players[1]!.skill).toBe(3);
    });
});

describe('a registered player picked into a row with hand-set stars', () => {
    it('gives that row the stars of the rating, as the old page does', () => {
        const form = newForm();
        form.setName(2, 'Bravo');
        form.setName(3, 'Charlie');
        form.update(3, { skill: 3 });
        form.pickPlayer(3, { nickname: 'Weak', code: 'w', rank: 1 });
        // The owner's answer kept the stars of the others, not of the row that is given to somebody else.
        expect(form.players[3]).toMatchObject({ skill: 1, handSkill: false });
    });
});

describe('the mode', () => {
    it('switches "hidden random teams" off, so that players need teams again', () => {
        const form = newForm();
        form.modeId.value = 5;
        form.hiddenTeams.value = true;
        form.modeId.value = 1;
        form.setName(1, 'A');
        form.setName(2, 'B');
        expect(form.hiddenTeams.value).toBe(false);
        expect(form.validate()).toBe(false);
    });

    it('"Gladiator" hides the VIP column, as every player is one', () => {
        const form = newForm();
        expect(form.showVip.value).toBe(true);
        form.modeId.value = 11;
        expect(form.showVip.value).toBe(false);
    });
});

describe('lists', () => {
    it('a table whose group is not listed leaves no group chosen', () => {
        const form = newForm({ ...catalog(), tables: [{ id: 3, name: '3', groupId: 77 }] });
        form.group.value = 1;
        form.tableId.value = 3;
        expect(form.group.value).toBeNull();
    });

    it('a playlist the arena no longer has is not sent', () => {
        const form = newForm();
        form.import({ playerCount: 0, playlist: 999 }, 'stars');
        expect(form.toExport()).not.toHaveProperty('playlist');
        expect(form.toLoadBody('load')).not.toHaveProperty('playlist');
    });
});

describe('the table of a game put into the form', () => {
    // Table 2 is free, table 3 is occupied by group 6 ("Birthday"); group 1 is "Testers".
    const game = (table: number, group: number | null): GameImport => ({
        playerCount: 0,
        table: { id: table },
        group: group === null ? null : { id: group, name: group === 1 ? 'Testers' : 'Birthday' },
    });

    it.each([
        ['no group, a free table', 2, null, 2, null],
        ['no group, a table others sit at', 3, null, null, null],
        ['its own group, a free table', 2, 1, 2, 1],
        ['its own group, a table others sit at', 3, 1, null, 1],
        ['its own group, the table it sits at', 3, 6, 3, 6],
    ])('%s: never goes under the group that merely sits there', (_, table, group, takenTable, takenGroup) => {
        const form = newForm();
        form.import(game(table, group), 'stars');
        // The result import gives a game with a table and no group the group sitting at the table.
        expect(form.tableId.value).toBe(takenTable);
        expect(form.group.value).toBe(takenGroup);
        expect(form.problems.value.table).toBe(takenTable === null ? 'occupied' : null);
    });

    it('of a finished game too, and the reason goes with the next change', () => {
        const form = newForm();
        form.import(game(3, null), 'rating');
        expect(form.tableId.value).toBeNull();
        form.hideResults.value = true;
        expect(form.problems.value.table).toBeNull();
    });
});

describe('a birthday mark set by hand', () => {
    const marked = () => {
        const form = newForm();
        form.setName(1, 'Petr');
        form.update(1, { birthday: true });
        return form;
    };

    it.each(['Petra', 'Petr Novák', 'Pet', 'petr', 'Peter'])('stays while the same name is typed on (%s)', (name) => {
        const form = marked();
        form.setName(1, name);
        expect(form.players[1]!.birthday).toBe(true);
    });

    it('goes when the field was emptied in between', () => {
        const form = marked();
        form.setName(1, '');
        form.setName(1, 'Jana');
        expect(form.players[1]!.birthday).toBe(false);
    });

    it('goes when the whole name is replaced by another one', () => {
        const form = marked();
        // Selecting all and typing: one change.
        form.setName(1, 'J');
        expect(form.players[1]!.birthday).toBe(false);
    });

    it('goes when another registered player is picked, and stays for the same one', () => {
        const form = newForm();
        const petr = { nickname: 'Petr', code: 'p', rank: 100 };
        form.pickPlayer(1, petr);
        form.update(1, { birthday: true });
        form.pickPlayer(1, petr);
        expect(form.players[1]!.birthday).toBe(true);
        form.pickPlayer(1, { nickname: 'Jana', code: 'j', rank: 100 });
        expect(form.players[1]!.birthday).toBe(false);
    });
});

describe('random teams and linked rows', () => {
    const named = (names: string[]) => {
        const form = newForm();
        names.forEach((name, i) => form.setName(i + 1, name));
        const random = useRandomTeams(form);
        random.selected.value = [0, 1];
        return { form, random };
    };

    it.each(['shuffle', 'shuffleFair'] as const)('%s deals two players of one name one by one', (kind) => {
        const { form, random } = named(['Petr', 'Petr', 'Jana', 'Eva']);
        let apart = 0;
        for (let seed = 0; seed < 20; seed++) {
            seedRandom(seed);
            random[kind]();
            if (form.players[1]!.team !== form.players[2]!.team) apart++;
        }
        expect(apart).toBeGreaterThan(0);
    });

    it.each(['shuffle', 'shuffleFair'] as const)('%s counts a registered player on two vests once', (kind) => {
        const { form, random } = named(['', '', 'B', 'C', 'D']);
        const record = { nickname: 'Alpha', code: 'a', rank: 300 };
        form.pickPlayer(1, record);
        form.pickPlayer(2, record);
        form.update(3, { skill: 3 });
        for (let seed = 0; seed < 20; seed++) {
            seedRandom(seed);
            random[kind]();
            expect(form.players[1]!.team).toBe(form.players[2]!.team);
            // Four people, two teams: two and two.
            const first = [1, 3, 4, 5].filter((vest) => form.players[vest]!.team === 0);
            expect(first, `seed ${seed}`).toHaveLength(2);
        }
    });
});
