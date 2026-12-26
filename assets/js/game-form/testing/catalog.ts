import { vi } from 'vitest';
import type { MaybeRefOrGetter } from 'vue';
import type { FormCatalog, GameExport } from '../types';
import { useGameForm, type GameForm } from '../useGameForm';

/** An arena: LaserMaxx colours, the seeded game modes with variations, music groups, a playlist, groups, tables. */
export const catalog = (): FormCatalog => ({
    vests: [1, 2, 3, 4, 5, 6, 7, 12].map((num) => ({ num })),
    teams: ['Red team', 'Green team', 'Blue team', 'Pink team', 'Yellow team', 'Ocean team'].map((defaultName, key) => ({
        key: key as 0 | 1 | 2 | 3 | 4 | 5,
        color: `#0000${key}0`,
        textColor: '#ffffff',
        defaultName,
    })),
    modes: [
        {
            id: 1,
            name: 'Team Deathmatch',
            label: 'Týmový deathmatch',
            description: '',
            type: 'TEAM',
            teams: [0, 1, 2, 3, 4, 5],
            variations: [
                {
                    id: 1,
                    name: 'Mines',
                    values: [
                        { suffix: '', label: 'Off' },
                        { suffix: '-BM', label: 'On' },
                    ],
                },
                {
                    id: 3,
                    name: 'Lives',
                    values: ['', '-L3', '-L5', '-L9', '-L15'].map((suffix) => ({ suffix, label: suffix || 'Unlimited' })),
                },
            ],
            script: '',
        },
        { id: 2, name: 'Deathmatch', label: 'Deathmatch', description: '', type: 'SOLO', teams: [2], variations: [], script: '' },
        { id: 4, name: 'Zakladny', label: 'Základny', description: '', type: 'TEAM', teams: [1, 2], variations: [], script: '' },
        { id: 5, name: 'Barvičky', label: 'Barvičky', description: '', type: 'TEAM', teams: [0, 1, 2, 3, 4, 5], variations: [], script: 'barvicky' },
        {
            id: 11,
            name: 'Gladiator',
            label: 'Gladiator',
            description: '',
            type: 'TEAM',
            teams: [0, 1, 2, 3, 4, 5],
            variations: [],
            script: 'gladiator',
        },
    ],
    music: [
        { id: 9, name: 'Silence', group: null },
        { id: 27, name: 'Rock C', group: 'Rock' },
        { id: 23, name: 'Rock A', group: 'Rock' },
        { id: 24, name: 'Rock B', group: 'Rock' },
        { id: 17, name: 'Pop A', group: 'Pop' },
        { id: 18, name: 'Pop B', group: 'Pop' },
    ],
    playlists: [
        { id: 1, name: 'Party', musicIds: [23, 17] },
        { id: 2, name: 'Calm', musicIds: [9, 18, 24] },
    ],
    groups: [
        { id: 1, name: 'Testers' },
        { id: 6, name: 'Birthday' },
    ],
    tables: [
        { id: 2, name: '2', groupId: null },
        { id: 3, name: '3', groupId: 6 },
    ],
});

export function memoryStorage(entries: Record<string, string> = {}): Storage {
    const items = new Map(Object.entries(entries));
    return {
        getItem: (key: string) => items.get(key) ?? null,
        setItem: (key: string, value: string) => void items.set(key, value),
        removeItem: (key: string) => void items.delete(key),
    } as Storage;
}

/** The colour each vest's row shows, '' for none: what the old page wrote on the vest's number cell. */
export const shownColours = (form: GameForm, offer: FormCatalog = catalog()): string[] =>
    offer.vests.map(({ num }) => {
        const team = form.entries.value[num]!.team;
        return team === null ? '' : offer.teams[team]!.color;
    });

export const newForm = (offer: MaybeRefOrGetter<FormCatalog> = catalog(), storage: Storage = memoryStorage()): GameForm =>
    useGameForm(offer, storage);

/** `Math.random()` from a seed (mulberry32): the same draws for today's code and the new one. */
export function seedRandom(seed: number): void {
    let state = seed >>> 0;
    vi.spyOn(Math, 'random').mockImplementation(() => {
        state = (state + 0x6d2b79f5) >>> 0;
        let t = state;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    });
}

/** As sent: through JSON. */
export const json = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T;

/** The export without the ratings behind the stars, which the old page did not keep (`reload.test.ts`). */
export function withoutRatings(exported: GameExport): GameExport {
    const copy = json(exported);
    for (const player of Object.values(copy.players)) delete player.rating;
    return copy;
}
