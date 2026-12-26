import { router } from '@inertiajs/vue3';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, type EffectScope } from 'vue';
import { catalog, json, memoryStorage, newForm } from './testing/catalog';
import type { GameImport } from './types';
import { useSavedForm } from './useSavedForm';
import { systemHref } from './useSystemChoice';

vi.mock('@inertiajs/vue3', () => ({ router: { replace: vi.fn() } }));

const scopes: EffectScope[] = [];
afterEach(() => {
    scopes.splice(0).forEach((scope) => scope.stop());
    vi.clearAllMocks();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

/** The page opening in a browser that remembers `entries`. */
function open(entries: Record<string, string> = {}, serverGame?: GameImport) {
    const storage = memoryStorage(entries);
    const scope = effectScope();
    scopes.push(scope);
    const leaveGame = vi.fn();
    const page = scope.run(() => {
        const form = newForm(catalog(), storage);
        const saved = useSavedForm(form, storage, leaveGame);
        saved.restore(serverGame);
        return { form, saved };
    })!;
    const stored = () => JSON.parse(storage.getItem('new-game-data') ?? 'null');
    return { ...page, storage, stored, leaveGame };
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
    it('fails no load when the storage is full', () => {
        const { saved, storage } = open({ 'new-game-data': JSON.stringify({ group: { id: -1, name: 'Testers' } }) });
        vi.spyOn(storage, 'setItem').mockImplementation(() => {
            throw new DOMException('full', 'QuotaExceededError');
        });
        vi.spyOn(console, 'error').mockImplementation(() => {});
        expect(() => saved.tableLoaded(3, null)).not.toThrow();
        expect(() => saved.groupMade('Testers', { id: 7, name: 'Testers' })).not.toThrow();
    });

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

    it('takes `game` out of the address once the server’s game is in, so a reload keeps later edits', async () => {
        const page = open({}, serverGame());
        expect(page.leaveGame).toHaveBeenCalledOnce();
        expect(open().leaveGame).not.toHaveBeenCalled();

        vi.stubGlobal('location', { href: 'http://lac/?system=2&game=g1#top' });
        scopes.push(effectScope());
        scopes.at(-1)!.run(() => {
            const storage = memoryStorage();
            useSavedForm(newForm(catalog(), storage), storage).restore(serverGame());
        });
        expect(router.replace).toHaveBeenCalledOnce();
        const [visit] = vi.mocked(router.replace).mock.calls[0]!;
        expect(visit).toMatchObject({ url: '/?system=2#top', preserveState: true, preserveScroll: true });
        // Going back in the history must not bring the game again.
        const props = visit.props as (current: Record<string, unknown>) => Record<string, unknown>;
        expect(props({ game: serverGame(), system: 2 })).toEqual({ game: null, system: 2 });

        // Another system must not take the game along.
        expect(systemHref('http://lac/?system=1&game=g1', 3)).toBe('http://lac/?system=3');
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
