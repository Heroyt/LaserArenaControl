// @vitest-environment happy-dom
/** Parity: the same operator actions on today's page and on the new form give the same export and load request. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { catalog, json, memoryStorage, newForm, seedRandom, shownColours, withoutRatings } from './testing/catalog';
import { openToday, type TodayPage } from './testing/todayPage';
import type { FormCatalog, GameMode } from './types';
import type { GameForm } from './useGameForm';
import { useRandomTeams } from './useRandomTeams';

beforeEach(() => {
    localStorage.clear();
    vi.spyOn(console, 'log').mockImplementation(() => {});
});
afterEach(() => vi.restoreAllMocks());

/** Both pages' export and load request, with the same draws for the music picks. */
function expectSame(today: TodayPage, form: GameForm) {
    seedRandom(7);
    const exported = today.export();
    seedRandom(7);
    expect(withoutRatings(form.toExport())).toEqual(exported);
    expect(json(form.toLoadBody('load'))).toEqual(today.loadBody('load'));
}

/** A game set up by hand: names, teams, stars, VIP, birthday, team names, mode, variations, group, table. */
function arrange(today: TodayPage, form: GameForm) {
    for (const [vest, name] of [
        [1, 'Alpha'],
        [2, 'Bravo'],
        [3, 'Příliš Žluťo'],
        [5, ' Delta '],
        [12, 'Echo'],
    ] as const) {
        today.type(vest, name);
        form.setName(vest, name);
    }
    for (const [vest, team] of [
        [1, 0],
        [2, 0],
        [3, 2],
        [5, 2],
        [6, 4],
    ] as const) {
        today.team(vest, team);
        form.setTeam(vest, team);
    }
    today.skill(2, 3);
    form.update(2, { skill: 3 });
    today.vip(1);
    form.update(1, { vip: true });
    today.birthday(3);
    form.update(3, { birthday: true });
    today.teamName(0, 'Reds');
    form.setTeamName(0, 'Reds');
    today.toggle('#hide-results');
    form.hideResults.value = true;
    today.variation(1, '-BM');
    form.setVariation(1, '-BM');
    today.variation(3, '-L9');
    form.setVariation(3, '-L9');
    today.music('24');
    form.music.value.value = '24';
    today.group('1');
    form.group.value = 1;
    today.table('2');
    form.tableId.value = 2;
}

describe('export and load request (POST /api/game/load/{system}, POST /prepared)', () => {
    it('match today’s for an untouched page', () => {
        const today = openToday(catalog());
        const form = newForm();
        // Today's hidden `groupName` is empty until the group changes, ours too.
        expectSame(today, form);
    });

    it('match today’s for a game set up by hand', () => {
        const today = openToday(catalog());
        const form = newForm();
        arrange(today, form);
        expectSame(today, form);
    });

    it('match today’s after every step of a longer session', () => {
        const today = openToday(catalog());
        const form = newForm();
        arrange(today, form);
        const steps: [string, () => void, () => void][] = [
            ['retype a name', () => today.type(2, 'Bravissimo'), () => form.setName(2, 'Bravissimo')],
            ['empty a name', () => today.type(12, ''), () => form.setName(12, '')],
            ['a two-team mode', () => today.mode(4), () => (form.modeId.value = 4)],
            ['solo with one colour', () => today.mode(2), () => (form.modeId.value = 2)],
            ['name a player in solo', () => today.type(7, 'Golf'), () => form.setName(7, 'Golf')],
            ['empty it again', () => today.type(7, ''), () => form.setName(7, '')],
            ['back to teams', () => today.mode(1), () => (form.modeId.value = 1)],
            ['group the music', () => today.toggle('#music-mode-grouped'), () => (form.music.grouped.value = true)],
            ['playlist', () => today.toggle('#playlists'), () => (form.music.usePlaylist.value = true)],
            ['no playlist', () => today.toggle('#playlists'), () => (form.music.usePlaylist.value = false)],
            [
                'single modes',
                () => {
                    seedRandom(3);
                    today.toggle('#music-mode-grouped');
                },
                () => {
                    seedRandom(3);
                    form.music.grouped.value = false;
                },
            ],
            ['longer stars', () => today.maxSkill(6), () => (form.maxSkill.value = 6)],
            ['shorter stars', () => today.maxSkill(3), () => (form.maxSkill.value = 3)],
            ['a new group', () => today.group('new'), () => (form.group.value = 'new')],
        ];
        for (const [step, onToday, onNew] of steps) {
            onToday();
            onNew();
            seedRandom(11);
            const exported = today.export();
            seedRandom(11);
            expect(withoutRatings(form.toExport()), step).toEqual(exported);
            const sent = today.loadBody();
            // F-37: today "New group" (the option's text) went as the name of a group that has none yet.
            if (sent.groupSelect === 'new') sent.groupName = '';
            expect(json(form.toLoadBody('load')), step).toEqual(sent);
        }
    });

    it('send no group name without a group (F-37)', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.group('6');
        form.group.value = 6;
        today.group('');
        form.group.value = null;
        // Today: `groupName` is the text of the option, "No group".
        expect(today.loadBody().groupName).toBe('Bez skupiny');
        expect(form.toLoadBody('load').groupName).toBe('');
    });

    it('take the hidden-teams field of the mode "Barvičky"', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.mode(5);
        form.modeId.value = 5;
        // `modes/barvicky.ts` adds this input; its script is loaded from /dist, not here.
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'hiddenTeams';
        hidden.value = '0';
        today.element<HTMLFormElement>('#new-game-content').appendChild(hidden);
        expectSame(today, form);
    });

    it('without the features `groups` and `tables` carry no group and table', () => {
        const offer = { ...catalog(), groups: null, tables: null };
        const today = openToday(offer);
        const form = newForm(offer);
        today.type(1, 'Alpha');
        form.setName(1, 'Alpha');
        expectSame(today, form);
        expect(form.toLoadBody('load')).not.toHaveProperty('groupSelect');
    });

    it('pick the music of the export inside a group and a playlist like today, with the same draws', () => {
        const today = openToday(catalog());
        const form = newForm();
        today.toggle('#music-mode-grouped');
        form.music.grouped.value = true;
        today.music('g-23-24-27');
        form.music.value.value = 'g-23-24-27';
        const picks = new Set<unknown>();
        for (let seed = 0; seed < 20; seed++) {
            seedRandom(seed);
            const exported = today.export();
            seedRandom(seed);
            expect(json(form.toExport()).music).toEqual(exported.music);
            picks.add(exported.music.id);
        }
        expect(picks.size).toBe(3);
        expect(form.toLoadBody('load').music).toBe('g-23-24-27');

        today.toggle('#playlists');
        form.music.usePlaylist.value = true;
        for (let seed = 0; seed < 20; seed++) {
            seedRandom(seed);
            const exported = today.export();
            seedRandom(seed);
            expect(json(form.toExport()).music).toEqual(exported.music);
        }
        expectSame(today, form);
    });

    it('remember the music switches in the browser under today’s keys', () => {
        openToday(catalog()).toggle('#music-mode-grouped');
        const storage = memoryStorage({ 'group-music-mode': localStorage.getItem('group-music-mode')! });
        expect(newForm(catalog(), storage).music.grouped.value).toBe(true);
        const form = newForm(catalog(), storage);
        form.music.usePlaylist.value = true;
        expect(storage.getItem('use-playlist')).toBe('1');
    });
});

describe('the colour of the vests', () => {
    /** Solo modes as arenas set them up: of several colours, of red only, of one whose load rule forces red, of no blue. */
    const arena = (): FormCatalog => {
        const offer = catalog();
        const solo = (id: number, teams: GameMode['teams'], loadTeam?: GameMode['loadTeam']): GameMode => {
            const name = `Solo ${id}`;
            return { id, name, label: name, description: '', type: 'SOLO', teams, variations: [], script: '', loadTeam };
        };
        const modes = [solo(12, [0, 1, 2, 3, 4, 5]), solo(13, [0]), solo(14, [0, 1, 2, 3, 4, 5], 0), solo(15, [1, 3])];
        return { ...offer, modes: [...offer.modes, ...modes] };
    };
    const todays = (today: TodayPage) => arena().vests.map(({ num }) => today.colour(num));
    const [red, green, blue] = arena().teams.map((team) => team.color);

    it('is today’s through a session with modes of one colour', () => {
        const today = openToday(arena());
        const form = newForm(arena());
        const record = { nickname: 'Delta', code: '9-TST01', rank: 350 };
        const steps: [string, () => void, () => void][] = [
            ['name', () => today.type(1, 'Alpha'), () => form.setName(1, 'Alpha')],
            ['name another', () => today.type(2, 'Bravo'), () => form.setName(2, 'Bravo')],
            ['name a third', () => today.type(3, 'Charlie'), () => form.setName(3, 'Charlie')],
            ['a team', () => today.team(1, 0), () => form.setTeam(1, 0)],
            ['another team', () => today.team(2, 1), () => form.setTeam(2, 1)],
            ['deathmatch takes them all', () => today.mode(2), () => (form.modeId.value = 2)],
            ['name in deathmatch', () => today.type(5, 'Echo'), () => form.setName(5, 'Echo')],
            ['clear a name', () => today.type(1, ''), () => form.setName(1, '')],
            ['a registered player', () => today.pick(4, record), () => form.pickPlayer(4, record)],
            ['clear a row', () => today.clearRow(3), () => form.clearPlayer(3)],
            ['back to teams keeps blue', () => today.mode(1), () => (form.modeId.value = 1)],
            ['red only', () => today.mode(13), () => (form.modeId.value = 13)],
            ['and back', () => today.mode(1), () => (form.modeId.value = 1)],
        ];
        for (const [step, onToday, onNew] of steps) {
            onToday();
            onNew();
            expect(shownColours(form, arena()), step).toEqual(todays(today));
        }
        expect(shownColours(form, arena()).filter(Boolean)).toEqual([red, red, red]);
    });

    it('is blue in a solo mode of several colours (today none), and the chosen teams come back', () => {
        const today = openToday(arena());
        const form = newForm(arena());
        for (const [vest, name] of [
            [1, 'Alpha'],
            [2, 'Bravo'],
            [3, 'Charlie'],
        ] as const) {
            today.type(vest, name);
            form.setName(vest, name);
        }
        today.team(2, 1);
        form.setTeam(2, 1);
        today.mode(12);
        form.modeId.value = 12;
        // Today the vest keeps the team chosen before, and a player without one stays grey; the loader sends blue.
        expect(todays(today).slice(0, 4)).toEqual(['', green, '', '']);
        expect(shownColours(form, arena()).slice(0, 4)).toEqual([blue, blue, blue, '']);
        expectSame(today, form);
        today.mode(1);
        form.modeId.value = 1;
        expect(shownColours(form, arena())).toEqual(todays(today));
    });

    it('is the one the mode’s load rule gives, whatever colours the mode allows', () => {
        const form = newForm(arena());
        form.setName(1, 'Alpha');
        form.modeId.value = 14;
        expect(shownColours(form, arena()).slice(0, 2)).toEqual([red, '']);
    });

    it('is the first allowed one in a solo mode without blue', () => {
        const form = newForm(arena());
        form.setName(1, 'Alpha');
        form.modeId.value = 15;
        expect(shownColours(form, arena()).slice(0, 2)).toEqual([green, '']);
    });

    it('stays off with hidden random teams', () => {
        const form = newForm();
        form.setName(1, 'Alpha');
        form.setTeam(1, 1);
        form.modeId.value = 5;
        form.hiddenTeams.value = true;
        expect(shownColours(form)[0]).toBe('');
        form.hiddenTeams.value = false;
        expect(shownColours(form)[0]).toBe(green);
    });
});

describe('linked players', () => {
    const same = (today: TodayPage, form: GameForm, vests: number[]) => {
        expectSame(today, form);
        for (const vest of vests) {
            expect(Boolean(form.links.value[vest]), `vest ${vest}`).toBe(today.player(vest).$name.closest('.linked') !== null);
        }
    };

    it('are linked, and get teams and stars together, like today', () => {
        const today = openToday(catalog());
        const form = newForm();
        const both = (name: string, ...vests: number[]) => {
            for (const vest of vests) {
                today.type(vest, name);
                form.setName(vest, name);
                // In a team: without one the new form links by code only (rules.test.ts).
                today.team(vest, 0);
                form.setTeam(vest, 0);
            }
        };
        both('Alpha', 1, 2, 3);
        both('Bravo', 4);
        same(today, form, [1, 2, 3, 4]);

        // ↑ in a name: everybody linked.
        today.key(2, 'ArrowUp');
        form.stepSkill(2, 1);
        same(today, form, [1, 2, 3, 4]);

        // Ctrl+digit: the linked rows move together.
        today.key(1, 'Digit3', true);
        form.assignTeam(1, 2);
        same(today, form, [1, 2, 3, 4]);

        // A click moves one row and breaks the link.
        today.team(2, 5);
        form.setTeam(2, 5);
        same(today, form, [1, 2, 3, 4]);

        // A click on the stars changes one row only, as today.
        today.skill(1, 3);
        form.update(1, { skill: 3 });
        same(today, form, [1, 2, 3, 4]);
        expect(form.players[3]!.skill).toBe(2);
    });

    it('by code stay linked across teams and names, like today', () => {
        const today = openToday(catalog());
        const form = newForm();
        const record = { nickname: 'Alpha', code: '9-TST01', rank: 350 };
        for (const vest of [1, 4]) {
            today.pick(vest, record);
            form.pickPlayer(vest, record);
        }
        today.team(1, 1);
        form.setTeam(1, 1);
        today.team(4, 3);
        form.setTeam(4, 3);
        same(today, form, [1, 4]);
        expect(form.links.value[1]!.vests).toEqual([1, 4]);
    });
});

describe('variations of the modes', () => {
    it('are remembered per mode under today’s key, in today’s shape', () => {
        const today = openToday(catalog());
        const storage = memoryStorage();
        const form = newForm(catalog(), storage);
        today.variation(1, '-BM');
        form.setVariation(1, '-BM');
        today.mode(4);
        form.modeId.value = 4;
        today.mode(1);
        form.modeId.value = 1;
        expect(JSON.parse(storage.getItem('modeVariationMemory')!)).toEqual(JSON.parse(localStorage.getItem('modeVariationMemory')!));
        expect(form.variations.value).toEqual({ 1: '-BM', 3: '' });

        // A page opened again offers them.
        expect(newForm(catalog(), storage).variations.value).toEqual({ 1: '-BM', 3: '' });
    });
});

describe('random teams', () => {
    const stars = [3, 1, 2, 1, 3, 2, 2, 1];

    for (const seed of [1, 2, 3, 4, 5, 6, 7, 8]) {
        for (const kind of ['shuffle', 'shuffleFair'] as const) {
            it(`${kind} with seed ${seed} deals as today`, () => {
                const today = openToday(catalog());
                const form = newForm();
                const random = useRandomTeams(form);
                catalog().vests.forEach(({ num }, i) => {
                    // Sometimes a row left empty. Linked rows differ from today on purpose (rules.test.ts).
                    const name = num === 6 && seed % 2 === 0 ? '' : `P${num}`;
                    today.type(num, name);
                    form.setName(num, name);
                    today.skill(num, stars[i]!);
                    form.update(num, { skill: stars[i] as 1 | 2 | 3 });
                });
                const colours = seed % 3 === 0 ? ([1, 2, 5] as const) : ([0, 3] as const);
                today.randomColours([...colours]);
                random.selected.value = [...colours];

                seedRandom(seed);
                if (kind === 'shuffle') today.game.shuffleTeams();
                else today.game.shuffleFairTeams();
                seedRandom(seed);
                expect(random[kind]()).toBe(true);
                expectSame(today, form);
            });
        }
    }

    it('with equal stars splits plainly, as today', () => {
        const today = openToday(catalog());
        const form = newForm();
        const random = useRandomTeams(form);
        for (const vest of [1, 2, 3, 4, 5]) {
            today.type(vest, `P${vest}`);
            form.setName(vest, `P${vest}`);
        }
        today.randomColours([0, 1]);
        random.selected.value = [0, 1];
        seedRandom(5);
        today.game.shuffleFairTeams();
        seedRandom(5);
        random.shuffleFair();
        expectSame(today, form);
    });
});

describe('validation', () => {
    const cases: [string, (today: TodayPage, form: GameForm) => void][] = [
        ['nobody', () => {}],
        ['one player', (today, form) => name(today, form, 1, 0)],
        ['two players without teams', (today, form) => (name(today, form, 1), name(today, form, 2))],
        ['one of two with a team', (today, form) => (name(today, form, 1, 0), name(today, form, 2))],
        ['one team only', (today, form) => (name(today, form, 1, 0), name(today, form, 2, 0))],
        ['two teams', (today, form) => (name(today, form, 1, 0), name(today, form, 2, 1))],
        [
            'an empty team name',
            (today, form) => {
                name(today, form, 1, 0);
                name(today, form, 2, 1);
                today.teamName(1, '');
                form.setTeamName(1, '');
            },
        ],
        [
            'solo without teams',
            (today, form) => {
                today.mode(2);
                form.modeId.value = 2;
                name(today, form, 1);
                name(today, form, 2);
            },
        ],
    ];

    function name(today: TodayPage, form: GameForm, vest: number, team?: 0 | 1): void {
        today.type(vest, `P${vest}`);
        form.setName(vest, `P${vest}`);
        if (team !== undefined) {
            today.team(vest, team);
            form.setTeam(vest, team);
        }
    }

    for (const [label, set] of cases) {
        it(`answers as today for ${label}`, () => {
            const today = openToday(catalog());
            const form = newForm();
            set(today, form);
            expect(form.validate()).toBe(today.validate('load'));
        });
    }
});
