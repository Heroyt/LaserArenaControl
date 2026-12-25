// @vitest-environment happy-dom
/**
 * The faults of the old page (inventory section 5, ids F-nn) that the new form fixes. Each test also shows what
 * today's page does with the same input.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { catalog, json, newForm, seedRandom } from './testing/catalog';
import { openToday, type TodayPage } from './testing/todayPage';
import type { GameImport } from './types';
import type { GameForm } from './useGameForm';
import { useRandomTeams } from './useRandomTeams';
import { systemHref, useSystemChoice } from './useSystemChoice';

beforeEach(() => {
    localStorage.clear();
    vi.spyOn(console, 'log').mockImplementation(() => {});
});
afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
});

/** Named players on both pages, each with a team or none. */
function players(today: TodayPage, form: GameForm, rows: [vest: number, team: 0 | 1 | 2 | 3 | null][]) {
    for (const [vest, team] of rows) {
        today.type(vest, `P${vest}`);
        form.setName(vest, `P${vest}`);
        if (team !== null) {
            today.team(vest, team);
            form.setTeam(vest, team);
        }
    }
}

const stars = (today: TodayPage, form: GameForm, vests: number[]) => ({
    today: vests.map((vest) => today.player(vest).skill),
    now: vests.map((vest) => form.players[vest]!.skill),
});

describe('validation', () => {
    it('F-02: hidden random teams need no teams, and the server is given players it keeps', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.mode(5);
        form.modeId.value = 5;
        players(today, form, [
            [1, null],
            [2, null],
        ]);
        // Today the script hides the team cells and Load is still refused: "assign a team".
        expect(today.validate()).toBe(false);

        form.hiddenTeams.value = true;
        expect(form.validate()).toBe(true);
        expect(form.problems.value.missingTeam).toEqual([]);
        expect(form.showTeams.value).toBe(false);
        const body = form.toLoadBody('load');
        expect(body.hiddenTeams).toBe('1');
        // Without a team `LasermaxxGameLoader` drops the player of a team mode before it shuffles the teams.
        expect([body.player[1]!.team, body.player[2]!.team, body.player[3]!.team]).toEqual(['0', '0', undefined]);
        expect(form.toExport().players[1]!.teamNum).toBeNull();
    });

    it('F-07 (the owner’s answer): a named player without a team is left out with a warning', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [
            [1, 0],
            [2, 1],
            [3, null],
        ]);
        // Today it loads without a word.
        expect(today.validate()).toBe(true);
        expect(form.validate()).toBe(true);
        expect(form.problems.value).toEqual({ rows: null, missingTeam: [3], colours: false, table: null });
    });

    it('F-07: with fewer than two players in teams the load is refused on their rows', () => {
        const form = newForm();
        form.setName(1, 'A');
        form.setTeam(1, 0);
        form.setName(2, 'B');
        expect(form.validate()).toBe(false);
        expect(form.problems.value.missingTeam).toEqual([2]);
    });

    it('a row without a name is no second team (today the load goes on with one team)', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [
            [1, 0],
            [2, 0],
        ]);
        today.team(3, 1);
        form.setTeam(3, 1);
        // Today the empty row's team counts, and the server is left with a single team.
        expect(today.validate()).toBe(true);
        expect(form.validate()).toBe(false);
        expect(form.problems.value.rows).toBe('two-teams');
    });

    it('F-08: Start from standby is checked like Load', () => {
        const today = openToday(catalog());
        const form = newForm();
        // Today an empty game goes to the console.
        expect(today.validate('start')).toBe(true);
        expect(form.validate()).toBe(false);
        expect(form.problems.value.rows).toBe('no-players');
    });

    it('F-35: what validation said is gone with the next change of the form', () => {
        const form = newForm();
        form.validate();
        expect(form.problems.value.rows).toBe('no-players');
        // Today the bubble stays over the variations until a name is typed.
        form.setVariation(1, '-BM');
        expect(form.problems.value.rows).toBeNull();

        const random = useRandomTeams(form);
        random.shuffle();
        expect(form.problems.value.rows).toBe('no-players');
        form.hideResults.value = true;
        expect(form.problems.value.rows).toBeNull();
    });
});

describe('random teams', () => {
    it('F-06: with fewer than two colours nobody loses the team', () => {
        const today = openToday(catalog());
        const form = newForm();
        const random = useRandomTeams(form);
        players(today, form, [
            [1, 0],
            [2, 1],
        ]);
        today.randomColours([2]);
        random.selected.value = [2];

        // Today every team is taken away before the colours are counted.
        today.game.shuffleTeams();
        expect(today.player(1).team).toBeNull();
        for (const split of [random.shuffle, random.shuffleFair]) {
            expect(split()).toBe(false);
            expect(form.problems.value.colours).toBe(true);
            expect([form.players[1]!.team, form.players[2]!.team]).toEqual([0, 1]);
        }
    });

    it('a fair split into more colours than players gives each a colour (today it can break off with no teams)', () => {
        const today = openToday(catalog());
        const form = newForm();
        const random = useRandomTeams(form);
        players(today, form, [
            [1, null],
            [2, null],
        ]);
        today.skill(1, 3);
        form.update(1, { skill: 3 });
        today.randomColours([0, 1, 2]);
        random.selected.value = [0, 1, 2];
        let broken = 0;
        for (let seed = 0; seed < 10; seed++) {
            seedRandom(seed);
            // Today a swap picks a player of an empty team: TypeError, after the teams were taken away.
            try {
                today.game.shuffleFairTeams();
            } catch (error) {
                expect(error).toBeInstanceOf(TypeError);
                expect(today.player(1).team).toBeNull();
                broken++;
            }
            seedRandom(seed);
            expect(random.shuffleFair()).toBe(true);
            expect(form.players[1]!.team).not.toBeNull();
            expect(form.players[2]!.team).not.toBeNull();
            expect(form.players[1]!.team).not.toBe(form.players[2]!.team);
        }
        expect(broken).toBeGreaterThan(0);
    });
});

describe('stars and birthday', () => {
    it('F-10: ↓ lowers the stars and wraps to the maximum (NG-038)', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [[1, null]]);
        // Today ↓ does nothing: the second branch tests ArrowUp again.
        today.key(1, 'ArrowDown');
        expect(today.player(1).skill).toBe(1);
        form.stepSkill(1, -1);
        expect(form.players[1]!.skill).toBe(3);
        form.stepSkill(1, -1);
        expect(form.players[1]!.skill).toBe(2);
    });

    it('F-11: typing in a name keeps a birthday mark set by hand, and drops one that came with a player', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [[1, null]]);
        today.birthday(1);
        form.update(1, { birthday: true });
        today.type(1, 'P1x');
        form.setName(1, 'P1x');
        // Today the mark is gone with the first key.
        expect(today.player(1).birthday).toBe(false);
        expect(form.players[1]!.birthday).toBe(true);

        vi.useFakeTimers({ now: new Date('2026-12-25T12:00:00+01:00') });
        form.pickPlayer(2, { nickname: 'Born', code: '9-TST03', rank: 100, birthday: '2000-12-25T00:00:00+01:00' });
        expect(form.players[2]!.birthday).toBe(true);
        form.setName(2, 'Somebody else');
        expect(form.players[2]!.birthday).toBe(false);
    });

    it('F-12 (the owner’s answer): picking a registered player leaves hand-set stars', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [
            [1, null],
            [2, null],
        ]);
        today.skill(1, 3);
        form.update(1, { skill: 3 });
        today.skill(2, 2);
        form.update(2, { skill: 2 });
        const record = { nickname: 'Alpha', code: '9-TST01', rank: 350 };
        today.pick(3, record);
        form.pickPlayer(3, record);
        const { today: before, now } = stars(today, form, [1, 2, 3]);
        // Today the hand-set 3 and 2 become 1.
        expect(before).toEqual([1, 1, 3]);
        expect(now).toEqual([3, 2, 3]);
    });

    it('registered players get the stars today gives them, hand-set ones of theirs stay', () => {
        const today = openToday(catalog());
        const form = newForm();
        const records = [
            { nickname: 'Alpha', code: 'a', rank: 600 },
            { nickname: 'Bravo', code: 'b', rank: 200 },
            { nickname: 'Charlie', code: 'c', rank: 420 },
        ];
        records.forEach((record, i) => {
            today.pick(i + 1, record);
            form.pickPlayer(i + 1, record);
        });
        expect(stars(today, form, [1, 2, 3]).now).toEqual(stars(today, form, [1, 2, 3]).today);

        form.update(2, { skill: 3 });
        form.pickPlayer(5, { nickname: 'Delta', code: 'd', rank: 700 });
        expect(form.players[2]!.skill).toBe(3);
    });

    it('a registered player on two vests keeps the stars of the rating (today they fall to one)', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [[2, null]]);
        const record = { nickname: 'Alpha', code: '9-TST01', rank: 350 };
        for (const vest of [1, 4]) {
            today.pick(vest, record);
            form.pickPlayer(vest, record);
        }
        const { today: before, now } = stars(today, form, [1, 4]);
        // Today the second linked row is rescaled from the stars just written, not from the rating.
        expect(before).toEqual([1, 1]);
        expect(now).toEqual([3, 3]);
    });

    it('two players of one name in a finished game keep their stars (today they fall to one)', () => {
        const game: GameImport = {
            playerCount: 3,
            mode: { id: 1, variations: [] },
            players: [
                { vest: 1, name: 'A', skill: 500, color: 0 },
                { vest: 2, name: 'A', skill: 500, color: 0 },
                { vest: 3, name: 'B', skill: 100, color: 2 },
            ],
            teams: {},
        };
        const today = openToday(catalog());
        const form = newForm();
        today.game.import(structuredClone(game));
        form.import(game, 'rating');
        const { today: before, now } = stars(today, form, [1, 2, 3]);
        expect(before).toEqual([1, 1, 2]);
        expect(now).toEqual([6, 6, 1]);
    });
});

describe('games put into the form', () => {
    /** What a prepared game gives back once the server keeps every field of the export (F-17). */
    const kept = (): GameImport => ({
        playerCount: 2,
        mode: { id: 1, variations: {} },
        players: {
            '1': { vest: 1, name: 'Alpha', skill: 2, color: 0, birthday: true },
            '2': { vest: 2, name: 'Bravo', skill: 3, color: 1 },
        },
        teams: {},
        hideResults: true,
        table: { id: 2 },
    });

    it('F-17: a prepared game gives back stars, birthday, hidden results and the table', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.game.import(kept());
        form.import(kept(), 'stars');
        const { today: before, now } = stars(today, form, [1, 2]);
        // Today the stars are rescaled as if they were ratings.
        expect(before).toEqual([1, 3]);
        expect(now).toEqual([2, 3]);
        expect(form.players[1]!.birthday).toBe(true);
        expect(form.hideResults.value).toBe(true);
        expect(form.tableId.value).toBe(2);
    });

    it('stars over three switch to the longer scale and stay', () => {
        const form = newForm();
        const game = kept();
        game.players = { '1': { vest: 1, name: 'A', skill: 5, color: 0 } };
        game.playerCount = 1;
        form.import(game, 'stars');
        expect(form.maxSkill.value).toBe(6);
        expect(form.players[1]!.skill).toBe(5);
    });

    it('a mode the arena no longer has keeps the default one (today the import breaks off)', () => {
        const game = { ...kept(), mode: { id: 99 }, music: { id: 18 } };
        const today = openToday(catalog());
        const form = newForm();
        expect(() => today.game.import(structuredClone(game))).toThrow(TypeError);
        form.import(game, 'stars');
        expect(form.modeId.value).toBe(1);
        expect(form.music.value.value).toBe('18');
    });

    const group = {
        id: 6,
        name: 'Birthday',
        players: [
            { name: 'Alpha', skill: 500, vest: 2 },
            { name: 'Bravo', skill: 300, vest: 2 },
            { name: 'Charlie', skill: 100, vest: null },
        ],
    };

    it('F-21: loading a group with nobody ticked changes nothing', () => {
        const today = openToday(catalog());
        const form = newForm();
        players(today, form, [[1, 0]]);
        // Today `groups.ts` imports a game of no players, which clears the form first.
        today.game.import({ playerCount: 0, players: {}, teams: {}, mode: { id: 1 }, music: { id: 9 } });
        expect(today.player(1).name).toBe('');
        const before = json(form.toExport());
        expect(form.loadGroup({ ...group, players: [] })).toBe(false);
        expect(json(form.toExport())).toEqual(before);
    });

    it('a group loaded on the vests keeps the variations and sits at its table (NG-137)', () => {
        const form = newForm();
        form.setVariation(1, '-BM');
        form.music.value.value = '17';
        expect(form.loadGroup(group)).toBe(true);
        // The favourite vest, then the lowest free ones from the end of the list.
        expect([1, 2, 3].map((vest) => form.players[vest]!.name)).toEqual(['Charlie', 'Alpha', 'Bravo']);
        // Today the variations of the mode fall back to the defaults.
        expect(form.variations.value[1]).toBe('-BM');
        expect(form.music.value.value).toBe('17');
        expect(form.group.value).toBe(6);
        expect(form.tableId.value).toBe(3);
    });

    it('a group’s teams take their colours and names, and vests are not overfilled', () => {
        const form = newForm({ ...catalog(), vests: [{ num: 1 }, { num: 2 }] });
        form.loadGroup({
            id: 1,
            name: 'Testers',
            players: group.players.map((player, i) => ({ ...player, team: { color: i < 2 ? 3 : 5, name: i < 2 ? 'Pinks' : 'Waves' } as const })),
        });
        expect([form.players[1]!.name, form.players[2]!.name]).toEqual(['Charlie', 'Alpha']);
        expect(form.teams.value.map(({ name, count }) => [name, count])).toEqual([
            ['Pinks', 1],
            ['Waves', 1],
        ]);
    });
});

describe('music overview (F-23)', () => {
    it('a group’s card chooses the group whatever the order of its modes', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.toggle('#music-mode-grouped');
        // Today the card's value is in the order of the list (`g-27-23-24`) and matches no option.
        today.music('g-27-23-24');
        expect(today.element<HTMLSelectElement>('#music-select').value).toBe('');
        form.music.pickGroup('Rock');
        expect(form.music.value.value).toBe('g-23-24-27');
        expect(form.music.grouped.value).toBe(true);
    });

    it('one mode of a card is chosen with the grouping switched off', () => {
        const form = newForm();
        form.music.grouped.value = true;
        form.music.pickMode(24);
        expect(form.music.grouped.value).toBe(false);
        expect(form.music.value.value).toBe('24');
        expect(form.toExport().music.id).toBe(24);
    });
});

describe('system select (F-24)', () => {
    it('shows the page’s system and opens another one with a single parameter (NG-003)', () => {
        const visit = vi.fn();
        const selected = useSystemChoice(2, visit);
        // Today no option is marked: the first system shows while the page is another one.
        expect(selected.value).toBe(2);
        selected.value = 2;
        expect(visit).not.toHaveBeenCalled();
        selected.value = 1;
        expect(visit).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('?system=1'));
        // Today each change appends one more `system`.
        expect(systemHref('http://lac/?system=1&tab=a&system=2', 3)).toBe('http://lac/?system=3&tab=a');
    });
});
