/** What a reload of the page, or the arena's lists changing under it, must not change. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive, shallowRef } from 'vue';
import { catalog, json, memoryStorage, newForm } from './testing/catalog';
import type { FormCatalog } from './types';
import type { GameForm } from './useGameForm';
import { useRandomTeams } from './useRandomTeams';

afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
});

/** The form of a page opened again: what the browser saved of the old one. */
function reloaded(form: GameForm): GameForm {
    const next = newForm();
    next.import(json(form.toExport()), 'stars');
    return next;
}

describe('a reload', () => {
    it('keeps the variations of a saved form that holds them as a list', () => {
        const form = newForm();
        // The old page saved this after a game without variations was imported and two were chosen.
        form.import({ playerCount: 0, mode: { id: 1, variations: [null, '-BM', null, '-L5'] } }, 'stars');
        expect(form.variations.value).toEqual({ 1: '-BM', 3: '-L5' });
        expect(form.toExport().mode.variations).toEqual({ 1: '-BM', 3: '-L5' });
    });

    it('reads a list the old page left in the remembered variations', () => {
        const storage = memoryStorage({ modeVariationMemory: '{"1":[null,"-BM",null,"-L5"]}' });
        const form = newForm(catalog(), storage);
        expect(form.variations.value).toEqual({ 1: '-BM', 3: '-L5' });
        expect(form.toExport().mode.variations).toEqual({ 1: '-BM', 3: '-L5' });
    });

    it('does not give one child’s birthday to the next name typed over it', () => {
        vi.useFakeTimers({ now: new Date('2026-12-25T12:00:00+01:00') });
        const form = newForm();
        form.pickPlayer(1, { nickname: 'Born', code: '9-TST03', rank: 100, birthday: '2000-12-25T00:00:00+01:00' });
        const next = reloaded(form);
        expect(next.players[1]!.birthday).toBe(true);
        next.setName(1, 'Other');
        expect(next.players[1]!.birthday).toBe(false);
    });

    it('keeps the stars of two players of one name in one team', () => {
        const form = newForm();
        for (const [vest, skill] of [
            [1, 3],
            [2, 1],
        ] as const) {
            form.setName(vest, 'Petr');
            form.setTeam(vest, 0);
            form.update(vest, { skill });
        }
        const next = reloaded(form);
        expect([next.players[1]!.skill, next.players[2]!.skill]).toEqual([3, 1]);
    });

    it('keeps the ratings the stars are scaled from', () => {
        const form = newForm();
        form.pickPlayer(1, { nickname: 'Strong', code: 'a', rank: 600 });
        form.pickPlayer(2, { nickname: 'Weak', code: 'b', rank: 200 });
        const next = reloaded(form);
        const record = { nickname: 'Third', code: 'c', rank: 210 };
        form.pickPlayer(3, record);
        next.pickPlayer(3, record);
        expect(form.players[3]!.skill).toBe(1);
        expect([1, 2, 3].map((vest) => next.players[vest]!.skill)).toEqual([1, 2, 3].map((vest) => form.players[vest]!.skill));
    });

    it('keeps "hidden random teams" on', () => {
        const form = newForm();
        form.modeId.value = 5;
        form.hiddenTeams.value = true;
        form.setName(1, 'A');
        form.setName(2, 'B');
        const next = reloaded(form);
        expect(next.hiddenTeams.value).toBe(true);
        expect(next.validate()).toBe(true);
    });

    it('still takes a saved form without the newer fields', () => {
        const form = newForm();
        form.import({ playerCount: 1, mode: { id: 5 }, players: { '1': { vest: 1, name: 'A', skill: 2, code: 'a' } }, teams: {} }, 'stars');
        expect(form.players[1]).toMatchObject({ name: 'A', skill: 2, realSkill: 2, handSkill: true });
        expect(form.hiddenTeams.value).toBe(false);
    });
});

describe('the arena’s lists changing under the open page', () => {
    it('a chosen group that is no longer listed is not sent', async () => {
        const offer = reactive(catalog());
        const form = newForm(offer);
        form.group.value = 6;
        offer.groups = [{ id: 1, name: 'Testers' }];
        await nextTick();
        expect(form.group.value).toBeNull();
        expect(form.toLoadBody('load')).toMatchObject({ groupSelect: '', groupName: '' });
        expect(form.toExport()).not.toHaveProperty('group');
    });

    it('a group an imported game brought stays, though it is not listed', () => {
        const offer = reactive(catalog());
        const form = newForm(offer);
        form.import({ playerCount: 0, group: { id: 99, name: 'Gone' } }, 'rating');
        offer.groups = [{ id: 1, name: 'Testers' }];
        expect(form.group.value).toBe(99);
        expect(form.toExport().group).toEqual({ id: 99, name: 'Gone', active: true });
    });

    it('a new vest gets an empty row, a removed one is not sent, and what is typed stays', () => {
        const offer = reactive(catalog());
        const form = newForm(offer);
        form.setName(1, 'Alpha');
        form.setName(2, 'Bravo');
        offer.vests = [...offer.vests, { num: 13 }];
        expect(form.entries.value[13]).toMatchObject({ name: '', team: null });
        form.setName(13, 'Charlie');
        expect(Object.values(form.toExport().players).map((player) => player.name)).toEqual(['Alpha', 'Bravo', 'Charlie']);

        offer.vests = offer.vests.filter((vest) => vest.num !== 1);
        expect(form.toLoadBody('load').player).not.toHaveProperty('1');
        expect(form.entries.value).not.toHaveProperty('1');
        expect(form.toExport().playerCount).toBe(2);
        expect(form.players[2]!.name).toBe('Bravo');
    });

    it('a removed team colour is taken from its players, a new one gets its name', () => {
        const offer = reactive(catalog());
        const form = newForm(offer);
        const random = useRandomTeams(form);
        random.selected.value = [0, 5];
        form.setName(1, 'Alpha');
        form.setTeam(1, 5);
        form.setTeamName(0, 'Reds');
        const ocean = offer.teams[5]!;
        offer.teams = offer.teams.slice(0, 5);
        expect(form.players[1]!.team).toBeNull();
        expect(form.toLoadBody('load').team).not.toHaveProperty('5');
        expect(random.selected.value).toEqual([0]);
        form.assignTeam(1, 5);
        expect(form.players[1]!.team).toBeNull();

        offer.teams = [...offer.teams, ocean];
        expect(form.toLoadBody('load').team[5]).toEqual({ name: 'Ocean team' });
        expect(form.toLoadBody('load').team[0]).toEqual({ name: 'Reds' });
    });
});

describe('what the page no longer offers', () => {
    /** The page's props: a new catalog replaces the old one. */
    function page() {
        const offer = shallowRef(catalog());
        const form = newForm(() => offer.value);
        return { offer, form, change: (part: Partial<FormCatalog>) => (offer.value = { ...offer.value, ...part }) };
    }

    it('a chosen mode that is switched off leaves the form as a choice of the first mode would', () => {
        const { offer, form, change } = page();
        form.modeId.value = 5;
        form.hiddenTeams.value = true;
        form.setName(1, 'A');
        form.setName(2, 'B');
        change({ modes: offer.value.modes.filter((mode) => mode.id !== 5) });
        expect(form.modeId.value).toBe(1);
        expect(form.hiddenTeams.value).toBe(false);
        // Players need teams again; none is sent as if the teams were hidden.
        expect(form.validate()).toBe(false);
        expect(form.toLoadBody('load').player[1]).not.toHaveProperty('team');
    });

    it('a colour the chosen mode stops allowing is taken from its players', () => {
        const { offer, form, change } = page();
        form.setName(1, 'A');
        form.setTeam(1, 0);
        change({ modes: offer.value.modes.map((mode) => (mode.id === 1 ? { ...mode, teams: [1, 2] } : mode)) });
        expect(form.players[1]!.team).toBeNull();
        expect(form.modeId.value).toBe(1);
    });

    it('a table that is gone is not sent', () => {
        const { form, change } = page();
        form.tableId.value = 2;
        change({ tables: [{ id: 3, name: '3', groupId: null }] });
        expect(form.tableId.value).toBeNull();
        expect(form.toLoadBody('load').tableSelect).toBe('');
    });

    it('a variation value that is gone falls back to the default, a variation that is gone is forgotten', () => {
        const { offer, form, change } = page();
        form.setVariation(1, '-BM');
        form.setVariation(3, '-L9');
        const mines = {
            id: 1,
            name: 'Mines',
            values: ['', '-NEW'].map((suffix) => ({ suffix, label: suffix })),
        };
        change({ modes: offer.value.modes.map((mode) => (mode.id === 1 ? { ...mode, variations: [mines] } : mode)) });
        expect(form.variations.value).toEqual({ 1: '' });
        expect(form.toLoadBody('load').variation).toEqual({ 1: '' });
        expect(form.toExport().mode.variations).toEqual({ 1: '' });
    });

    it('a music mode that is gone gives way to the default', () => {
        const { offer, form, change } = page();
        form.music.value.value = '24';
        change({ music: offer.value.music.filter((mode) => mode.id !== 24) });
        expect(form.music.value.value).toBe('9');
        expect(form.toLoadBody('load').music).toBe('9');
    });

    it('a chosen music group stays chosen when its modes change, and goes when it is gone', () => {
        const { offer, form, change } = page();
        form.music.grouped.value = true;
        form.music.value.value = 'g-23-24-27';
        change({ music: offer.value.music.filter((mode) => mode.id !== 24) });
        expect(form.music.value.value).toBe('g-23-27');
        change({ music: offer.value.music.filter((mode) => mode.group !== 'Rock') });
        expect(form.music.value.value).toBe('9');
    });

    it('a playlist that is gone gives way to the first one', () => {
        const { offer, form, change } = page();
        form.music.usePlaylist.value = true;
        form.music.playlistId.value = 2;
        change({ playlists: offer.value.playlists.filter((list) => list.id !== 2) });
        expect(form.toLoadBody('load').playlist).toBe('1');
    });
});

describe('linked players', () => {
    it('a player without a team is not the one of the same name in the first team', () => {
        const form = newForm();
        form.setName(1, 'Petr');
        form.setName(2, 'Petr');
        form.setTeam(2, 0);
        expect(form.links.value).toEqual({});
        form.stepSkill(1, 1);
        expect([form.players[1]!.skill, form.players[2]!.skill]).toEqual([2, 1]);
    });
});

describe('the rows the page draws', () => {
    it('are the same objects for the rows nothing was typed in', () => {
        const form = newForm();
        form.setName(2, 'Bravo');
        const before = form.entries.value;
        form.setName(1, 'Alpha');
        const after = form.entries.value;
        expect(after[1]).not.toBe(before[1]);
        expect(after[2]).toBe(before[2]);
        expect(after[3]).toBe(before[3]);
    });
});
