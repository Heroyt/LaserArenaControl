// @vitest-environment happy-dom
/** Parity: the same game put into today's page and into the new form gives the same export and load request. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { catalog, json, newForm, seedRandom, withoutRatings } from './testing/catalog';
import { openToday, type TodayPage } from './testing/todayPage';
import type { FormCatalog, GameImport } from './types';
import type { GameForm } from './useGameForm';

beforeEach(() => {
    localStorage.clear();
    vi.spyOn(console, 'log').mockImplementation(() => {});
});
afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
});

function expectSame(today: TodayPage, form: GameForm, label?: string) {
    seedRandom(7);
    const exported = today.export();
    seedRandom(7);
    const now = withoutRatings(form.toExport());
    const sent = today.loadBody();
    const { variations, ...mode } = exported.mode;
    const { variations: kept, ...nowMode } = now.mode;
    expect({ ...now, mode: nowMode }, label).toEqual({ ...exported, mode });
    // A game without variations, and a form saved after one, leave today's memory a list, which its export carries
    // as it is (`[null, "-BM", null, "-L5"]`). What that list means is what today's form sends.
    expect(kept, label).toEqual(Array.isArray(variations) ? (sent.variation ?? {}) : variations);
    // F-37: today "No group" (the option's text) goes as the name.
    if (sent.groupSelect === '') sent.groupName = '';
    expect(json(form.toLoadBody('load')), label).toEqual(sent);
}

/** A finished game, as `?game=` and the last games give it (`Game::jsonSerialize()`): skills are ratings. */
const finished = (): GameImport => ({
    playerCount: 5,
    mode: { id: 1, name: 'Team Deathmatch', variations: { '1': '-BM', '3': '-L9' } },
    music: { id: 24 },
    group: { id: 6, name: 'Birthday', active: true },
    table: { id: 3, name: '3' },
    players: [
        { vest: 1, name: 'Alpha', skill: 520, avgSkill: 610, color: 0, vip: true, code: '9-TST01' },
        { vest: 2, name: 'Bravo', skill: 180, color: 2, birthday: true },
        { vest: 3, name: 'Charlie', skill: 350, color: 0 },
        { vest: 5, name: 'Delta', skill: 410, color: 2 },
        // No such vest here.
        { vest: 9, name: 'Echo', skill: 900, color: 2 },
    ],
    teams: { '0': { name: 'Reds', color: 0 }, '2': { name: 'Blues', color: 2 } },
});

/** As `GET /prepared` answers with a `GameLoadData`: defaults for what was not sent, no stars. */
const prepared = (): GameImport => ({
    playerCount: 3,
    mode: { id: 0, name: 'Zakladny', variations: [] },
    music: null,
    playlist: null,
    group: { id: -1, name: 'Oslava' },
    players: {
        '1': { vest: 1, name: 'Jana', color: 1, vip: false, code: '' },
        '7': { vest: 7, name: 'Pavel', color: 2, vip: true, code: '' },
        '12': { vest: 12, name: 'Kuba', color: 1, vip: false, code: '' },
    },
    teams: [],
});

/** A saved form of the old page: skills are stars. */
const saved = (): GameImport => ({
    playerCount: 3,
    mode: { id: 1, name: 'Týmový deathmatch', variations: { '1': '', '3': '-L5' } },
    music: { id: 18 },
    playlist: 2,
    hideResults: true,
    players: {
        '1': { vest: 1, name: 'Alpha', skill: 1, color: 0, vip: false, birthday: false, code: '' },
        '2': { vest: 2, name: 'Bravo', skill: 3, color: 4, vip: true, birthday: true, code: '9-TST02' },
        '3': { vest: 3, name: 'Charlie', skill: 2, color: 4, vip: false, birthday: false, code: '' },
    },
    teams: { '0': { name: 'Reds', color: 0 }, '4': { name: 'Yellows', color: 4 } },
    group: { id: 1, name: 'Testers', active: true },
    table: { id: 2, name: '2' },
});

const fixtures = import.meta.glob<GameImport>('../../../tests/Fixtures/PreparedGames/*.json', { eager: true, import: 'default' });

/** What `GET /prepared` answers for a stored body: `GameLoadData`'s defaults for what was not sent. */
function listed(sent: GameImport): GameImport {
    const game = structuredClone(sent);
    return { teams: [], music: null, playlist: null, group: null, ...game, mode: { id: 0, name: '', variations: [], ...game.mode } };
}

/** The arena the fixtures are from: its mode 5 is a plain team deathmatch, under the name they send. */
function fixtureArena(): FormCatalog {
    const offer = catalog();
    const modes = offer.modes.map((mode) => (mode.id === 5 ? { ...mode, name: 'Team deathmatch', script: '' as const } : mode));
    return { ...offer, modes };
}

const games: [string, () => GameImport, 'stars' | 'rating', (() => FormCatalog)?][] = [
    ['a finished game', finished, 'rating'],
    ['a finished game of a group no longer listed', () => ({ ...finished(), group: { id: 99, name: 'Gone' } }), 'rating'],
    ['a finished game without variations', () => ({ ...finished(), mode: { id: 1, variations: [] } }), 'rating'],
    [
        'a finished game with low ratings',
        () => ({
            ...finished(),
            players: [
                { vest: 1, name: 'A', skill: 2, color: 0 },
                { vest: 2, name: 'B', skill: 3, color: 1 },
            ],
        }),
        'rating',
    ],
    [
        'a finished game with equal ratings',
        () => ({
            ...finished(),
            players: [
                { vest: 1, name: 'A', skill: 300, color: 0 },
                { vest: 2, name: 'B', skill: 300, color: 1 },
            ],
        }),
        'rating',
    ],
    ['a finished solo game', () => ({ ...finished(), mode: { id: 2 } }), 'rating'],
    ['a finished game of two-colour mode', () => ({ ...finished(), mode: { id: 4 } }), 'rating'],
    ['a finished game with a music of a group', () => ({ ...finished(), music: { id: 23 } }), 'rating'],
    ['a finished game with a music the arena removed', () => ({ ...finished(), music: { id: 999 } }), 'rating'],
    ['a prepared game', prepared, 'stars'],
    ['a saved form of the old page', saved, 'stars'],
    ['a saved form with the choices in a list', () => ({ ...saved(), mode: { id: 1, variations: [null, '-BM', null, '-L5'] } }), 'stars'],
    ...Object.entries(fixtures).map(([file, data]): [string, () => GameImport, 'stars', () => FormCatalog] => [
        `the fixture ${file.split('/').at(-1)}, as it is listed`,
        () => listed(data),
        'stars',
        fixtureArena,
    ]),
];

describe('import()', () => {
    it('is compared on the prepared games of the fixtures', () => {
        expect(Object.keys(fixtures)).toHaveLength(9);
    });

    for (const [label, game, skills, arena = catalog] of games) {
        it(`of ${label} ends as today`, () => {
            const offer = arena();
            const today = openToday(offer);
            const form = newForm(offer);
            today.game.import(game());
            form.import(game(), skills);
            expectSame(today, form);
        });
    }

    it('with grouped music chooses the group of the game’s music, as today', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.toggle('#music-mode-grouped');
        form.music.grouped.value = true;
        today.game.import(finished());
        form.import(finished(), 'rating');
        expect(form.music.value.value).toBe('g-23-24-27');
        expectSame(today, form);
    });

    it('replaces a filled form, as today', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.type(6, 'Old');
        form.setName(6, 'Old');
        today.team(6, 3);
        form.setTeam(6, 3);
        today.teamName(3, 'Old team');
        form.setTeamName(3, 'Old team');
        today.toggle('#hide-results');
        form.hideResults.value = true;
        today.table('2');
        form.tableId.value = 2;
        today.game.import(prepared());
        form.import(prepared(), 'stars');
        expectSame(today, form);
    });

    it('selects the group of the table when the game brings only a table', () => {
        const form = newForm();
        form.import({ playerCount: 0, table: { id: 3 } }, 'rating');
        // Today `tables.ts` selects the group of an occupied table on the change of the select.
        expect(form.group.value).toBe(6);
        expect(form.tableId.value).toBe(3);
    });

    it('of the export gives the export back', () => {
        const form = newForm();
        form.import(finished(), 'rating');
        seedRandom(2);
        const exported = json(form.toExport());
        const other = newForm();
        other.import(exported, 'stars');
        seedRandom(2);
        expect(json(other.toExport())).toEqual(exported);
    });
});

describe('the operator’s actions on rows', () => {
    const fill = (today: TodayPage, form: GameForm) => {
        today.game.import(saved());
        form.import(saved(), 'stars');
    };

    it('clear a row and everything as today', () => {
        const today = openToday(catalog());
        const form = newForm();
        fill(today, form);
        today.clearRow(2);
        form.clearPlayer(2);
        expectSame(today, form);
        today.clearAll();
        form.clearAll();
        expectSame(today, form);
    });

    it('swap two rows as today', () => {
        vi.useFakeTimers();
        const today = openToday(catalog());
        const form = newForm();
        fill(today, form);
        for (const [a, b] of [
            [1, 2],
            [3, 7],
        ] as const) {
            today.swap(a, b);
            vi.advanceTimersByTime(50);
            form.swap(a, b);
            expectSame(today, form, `${a} and ${b}`);
        }
    });
});
