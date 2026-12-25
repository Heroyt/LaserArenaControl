/** Rules of the form that no comparison with today's page pins down. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { catalog, newForm } from './testing/catalog';

afterEach(() => vi.useRealTimers());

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
        form.setName(1, 'Other');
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
