import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, type EffectScope } from 'vue';
import { catalog, json, memoryStorage, newForm } from './testing/catalog';
import type { GameImport } from './types';
import { useSavedForm } from './useSavedForm';

const scopes: EffectScope[] = [];
afterEach(() => {
    scopes.splice(0).forEach((scope) => scope.stop());
    vi.restoreAllMocks();
});

/** The page opening in a browser that remembers `entries`. */
function open(entries: Record<string, string> = {}, serverGame?: GameImport) {
    const storage = memoryStorage(entries);
    const scope = effectScope();
    scopes.push(scope);
    const page = scope.run(() => {
        const form = newForm(catalog(), storage);
        const saved = useSavedForm(form, storage);
        saved.restore(serverGame);
        return { form, saved };
    })!;
    const stored = () => JSON.parse(storage.getItem('new-game-data') ?? 'null');
    return { ...page, storage, stored };
}

const serverGame = (): GameImport => ({
    playerCount: 2,
    mode: { id: 4, variations: [] },
    players: [
        { vest: 1, name: 'Server A', skill: 500, color: 1 },
        { vest: 2, name: 'Server B', skill: 100, color: 2 },
    ],
    teams: {},
});

describe('the saved form', () => {
    it('keeps every change, the variations too, and comes back after a reload (NG-090)', async () => {
        const first = open();
        expect(first.stored()).toBeNull();
        first.form.setName(3, 'Alpha');
        first.form.setTeam(3, 2);
        first.form.update(3, { skill: 2, vip: true });
        await nextTick();
        // The old page saved a variation only with the next change of something else.
        first.form.setVariation(1, '-BM');
        await nextTick();
        expect(first.stored().mode.variations).toEqual({ 1: '-BM', 3: '' });
        expect(first.stored().players[3]).toMatchObject({ name: 'Alpha', teamNum: 2, skill: 2, vip: true });

        const again = open({ 'new-game-data': first.storage.getItem('new-game-data')! });
        expect(json(again.form.toExport())).toEqual(first.stored());
        expect(again.form.players[3]!.skill).toBe(2);
    });

    it('gives way to the game the server sent, which is then saved (NG-091)', async () => {
        const first = open();
        first.form.setName(5, 'Saved');
        await nextTick();
        const page = open({ 'new-game-data': first.storage.getItem('new-game-data')! }, serverGame());
        expect(page.form.players[5]!.name).toBe('');
        expect(page.form.players[1]!.name).toBe('Server A');
        // A finished game's ratings become stars.
        expect(page.form.maxSkill.value).toBe(6);
        expect(page.form.players[1]!.skill).toBe(6);
        await nextTick();
        expect(page.stored().players[1].name).toBe('Server A');
    });

    it.each([
        ['damaged text', '{damaged'],
        ['another version of the form', '{"playerCount":1,"mode":{"id":4},"players":{"1":null}}'],
    ])('is forgotten with %s, and the form is empty', async (_, saved) => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const page = open({ 'new-game-data': saved });
        expect(page.form.activeVests.value).toEqual([]);
        expect(page.form.modeId.value).toBe(1);
        expect(page.storage.getItem('new-game-data')).toBeNull();
    });
});
