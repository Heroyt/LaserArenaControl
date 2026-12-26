import type { Meta, StoryObj } from '@storybook/vue3';
import { h, onBeforeUnmount, onMounted, ref } from 'vue';
import { caption, inLanguage, stack, teams, themes } from '../../stories/lac';
import type { PackSign, PlayerEntry, PlayerRecord, Vest } from '../gameTypes';
import AppVestList from './AppVestList.vue';

type ListVest = Pick<Vest, 'num' | 'type' | 'status' | 'info'>;
const vest = (num: number, extra: Partial<Vest> = {}): ListVest => ({ num, type: num > 11 ? 'gun' : 'vest', status: 'ok', info: '', ...extra });
const player = (extra: Partial<PlayerEntry> = {}): PlayerEntry => ({
    name: '',
    team: null,
    skill: 1,
    vip: false,
    birthday: false,
    registered: false,
    ...extra,
});
const sign: PackSign = {
    severity: 'bad',
    battery: true,
    label: 'Vesta 5',
    reasons: [{ text: 'Vesta 5 neposlala výsledky.', hint: 'Před další hrou ji nabijte.' }],
};
const found: PlayerRecord[] = [
    { code: '9-TST01', nickname: 'Alpha Test', rank: 200 },
    { code: '9-TST02', nickname: 'Alpine', rank: 100 },
];

/** A list that keeps its own players, so that typing, swapping and the vest status work in the Storybook. */
const listOf = (options: {
    slow?: boolean;
    vests: ListVest[];
    players: Record<number, PlayerEntry>;
    problems?: { rows: 'no-players' | 'two-teams' | null; missingTeam: number[] };
    links?: Record<number, { hash: number; color: string }>;
    warningPlace?: 'line' | 'bubble';
    packs?: Record<number, PackSign>;
    solo?: boolean;
    width?: string;
}) =>
    h({
        setup() {
            const vests = ref(options.vests);
            const players = ref({ ...options.players });
            const suggestions = ref<{ vest: number; players: PlayerRecord[] } | null>(null);
            const said = ref('');
            // Lets a test take a vest away, as a change of the system would.
            const remove = (event: Event) => (vests.value = vests.value.filter((item) => item.num !== (event as CustomEvent<number>).detail));
            onMounted(() => window.addEventListener('story:remove-vest', remove));
            onBeforeUnmount(() => window.removeEventListener('story:remove-vest', remove));
            let answers = 0;
            const set = (num: number, patch: Partial<PlayerEntry>) =>
                (players.value = { ...players.value, [num]: { ...(players.value[num] ?? player()), ...patch } });
            return () =>
                h('div', { style: { inlineSize: options.width ?? '40rem', maxInlineSize: '100%' } }, [
                    h(AppVestList, {
                        ...options,
                        vests: vests.value,
                        players: players.value,
                        teams,
                        suggestions: suggestions.value,
                        packsUrl: '#packs',
                        onUpdate: set,
                        onStepSkill: (num: number, step: number) =>
                            set(num, { skill: ((((players.value[num]?.skill ?? 1) - 1 + step + 3) % 3) + 1) as 1 | 2 | 3 }),
                        onAssignTeam: (num: number, team: PlayerEntry['team']) => set(num, { team }),
                        onClearPlayer: (num: number) => (players.value = { ...players.value, [num]: player() }),
                        onSwap: (from: number, to: number) => {
                            players.value = { ...players.value, [from]: players.value[to] ?? player(), [to]: players.value[from] ?? player() };
                            said.value = `prohozeno ${from} a ${to}`;
                        },
                        onSearch: (num: number) => (said.value = `hledat hráče pro vestu ${num}`),
                        onQuery: (num: number, text: string) =>
                            (suggestions.value = {
                                vest: num,
                                players: found.filter((item) => item.nickname.toLowerCase().startsWith(text.toLowerCase())),
                            }),
                        onPickPlayer: (num: number, item: PlayerRecord) => set(num, { name: item.nickname, registered: true }),
                        onVestStatus: (num: number, value: { status: Vest['status']; info: string }) => {
                            const apply = () => (vests.value = vests.value.map((item) => (item.num === num ? { ...item, ...value } : item)));
                            said.value = `stav vesty ${num}: ${value.status} ${value.info}`;
                            if (!options.slow) apply();
                            // A slow server: only the answer to the first save arrives, late, when newer text is typed.
                            else if (!answers++) setTimeout(() => (apply(), (said.value = `odpověď: ${value.info}`)), 2000);
                        },
                        onCharged: (num: number) => (said.value = `nabitá ${num}`),
                    }),
                    h('p', { role: 'status', style: { fontSize: 'var(--step--1)', margin: 0 } }, said.value),
                ]);
        },
    });

const filled = {
    vests: [1, 2, 3, 4, 5, 6, 7, 8].map((num) =>
        vest(num, num === 3 ? { status: 'playable', info: 'Testovací poznámka' } : num === 8 ? { status: 'broken' } : {}),
    ),
    players: {
        1: player({ name: 'Alpha', team: 0 }),
        2: player({ name: 'Bravo', team: 1, registered: true, skill: 2 }),
        3: player({ name: 'Charlie', team: 2, vip: true }),
        4: player({ name: 'Delta', birthday: true }),
        5: player({ name: 'Golf', team: 3 }),
        6: player({ name: 'Golf', team: 3 }),
        7: player({ name: 'Hotel', team: 4 }),
    },
    problems: { rows: null, missingTeam: [4] },
    links: { 5: { hash: 5, color: '#f58231' }, 6: { hash: 5, color: '#f58231' } },
    packs: { 5: sign },
};

const meta = { title: 'LAC/Hra/AppVestList' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Vyplneny: Story = {
    name: 'Vyplněný',
    render: () => ({ setup: () => () => h('div', { style: { paddingBlockStart: '1rem', paddingInline: '0.5rem' } }, [listOf(filled)]) }),
};
export const Prazdny: Story = {
    name: 'Prázdný',
    render: () => ({
        setup: () => () => listOf({ vests: Array.from({ length: 20 }, (_, i) => vest(i + 1)), players: {} }),
    }),
};
// A colour of its own for each group here: its number stands for the hash.
const link = (color: string) => ({ hash: parseInt(color.slice(1), 16), color });
/** Six rows, one of each team colour, in three groups of merged results. */
const linked = {
    vests: [1, 2, 3, 4, 5, 6].map((num) => vest(num)),
    players: {
        1: player({ name: 'Golf', team: 0 }),
        2: player({ name: 'Golf', team: 1 }),
        3: player({ name: 'India', team: 2 }),
        4: player({ name: 'India', team: 3 }),
        5: player({ name: 'Kilo', team: 4 }),
        6: player({ name: 'Kilo', team: 5 }),
    },
    links: { 1: link('#e6194b'), 2: link('#e6194b'), 3: link('#4363d8'), 4: link('#4363d8'), 5: link('#ffe119'), 6: link('#ffe119') },
};

export const Propojeni: Story = {
    name: 'Propojení na všech barvách týmů',
    render: () => ({
        setup: () => () =>
            themes(
                () =>
                    stack([
                        caption('Jedna skupina: jen znak'),
                        listOf({
                            vests: [vest(1), vest(2)],
                            players: { 1: player({ name: 'Golf', team: 0 }), 2: player({ name: 'Golf', team: 0 }) },
                            links: { 1: link('#f58231'), 2: link('#f58231') },
                        }),
                        caption('Tři skupiny: znak s číslem skupiny'),
                        listOf(linked),
                    ]),
                '44rem',
            ),
    }),
};

/** Four players without a team one below another, after two with teams. */
const left = {
    vests: [1, 2, 3, 4, 5, 6].map((num) => vest(num)),
    players: {
        1: player({ name: 'Alpha', team: 0 }),
        2: player({ name: 'Bravo', team: 1 }),
        3: player({ name: 'Charlie' }),
        4: player({ name: 'Delta' }),
        5: player({ name: 'Echo' }),
        6: player({ name: 'Foxtrot' }),
    },
    problems: { rows: null, missingTeam: [3, 4, 5, 6] },
};

export const BezTymu: Story = {
    name: 'Hráči bez týmu pod sebou',
    render: () => ({
        setup: () => () =>
            themes(
                () =>
                    stack([
                        caption('Řádek pod hráčem (doporučeno): nic nezakrývá'),
                        listOf(left),
                        caption('Bubliny nad řádkem (jako dnes): každá zakrývá řádek nad sebou'),
                        listOf({ ...left, warningPlace: 'bubble' }),
                    ]),
                '44rem',
            ),
    }),
};

export const Stavy: Story = {
    name: 'Chyby a sólo',
    render: () => ({
        setup: () => () =>
            themes(
                () =>
                    stack(
                        [
                            caption('Aspoň dva hráči (chyba blokuje nahrání)'),
                            h('div', { style: { paddingBlockStart: '3rem' } }, [
                                listOf({ vests: [vest(1), vest(2)], players: {}, problems: { rows: 'no-players', missingTeam: [] } }),
                            ]),
                            caption('Aspoň dva týmy'),
                            h('div', { style: { paddingBlockStart: '3rem' } }, [
                                listOf({
                                    vests: [vest(1)],
                                    players: { 1: player({ name: 'Alpha', team: 0 }) },
                                    problems: { rows: 'two-teams', missingTeam: [] },
                                }),
                            ]),
                            caption('Hráč bez týmu, když se bez něj nahrát nedá (tým má jen jeden)'),
                            h('div', { style: { paddingBlockStart: '3rem' } }, [
                                listOf({
                                    vests: [vest(1), vest(2)],
                                    players: { 1: player({ name: 'Alpha', team: 0 }), 2: player({ name: 'Bravo' }) },
                                    problems: { rows: null, missingTeam: [2] },
                                }),
                            ]),
                            caption('Mód bez týmů'),
                            listOf({ vests: [vest(1), vest(12)], players: { 1: player({ name: 'Alpha', team: 2 }) }, solo: true }),
                            inLanguage('de_DE', () =>
                                listOf({
                                    vests: [vest(1), vest(2), vest(3)],
                                    players: {
                                        1: player({ name: 'Golf', team: 0 }),
                                        2: player({ name: 'Hotel', team: 1 }),
                                        3: player({ name: 'Juliett' }),
                                    },
                                    problems: { rows: null, missingTeam: [3] },
                                }),
                            ),
                        ],
                        '0.75rem',
                    ),
                '44rem',
            ),
    }),
};
/** Presses a control once it is there: a sample in another language is mounted after its texts have loaded. */
const press = async (canvas: HTMLElement, selector: string) => {
    let control = canvas.querySelector<HTMLElement>(selector);
    for (let tries = 0; !control && tries < 100; tries++) {
        await new Promise((resolve) => setTimeout(resolve, 50));
        control = canvas.querySelector<HTMLElement>(selector);
    }
    control!.click();
};
export const PanelStavu: Story = {
    name: 'Panel stavu vesty',
    render: () => ({ setup: () => () => h('div', { style: { minBlockSize: '28rem' } }, [listOf(filled)]) }),
    play: async ({ canvasElement }) => press(canvasElement, '[data-vest="3"] .app-vest-number__button'),
};
export const PanelSady: Story = {
    name: 'Panel sady',
    render: () => ({ setup: () => () => h('div', { style: { minBlockSize: '28rem' } }, [listOf(filled)]) }),
    play: async ({ canvasElement }) => press(canvasElement, '[data-vest="5"] .app-vest-number__sign'),
};
/** The sample mounts after its texts have loaded: the panel is opened by hand, on the number of vest 3. */
export const PanelStavuNemecky: Story = {
    name: 'Panel stavu vesty německy',
    render: () => ({ setup: () => () => h('div', { style: { minBlockSize: '28rem' } }, [inLanguage('de_DE', () => listOf(filled))]) }),
};
export const Pomala: Story = { name: 'Pomalá odpověď', render: () => ({ setup: () => () => listOf({ ...filled, slow: true }) }) };
export const StejnaBarva: Story = {
    name: 'Dvě skupiny stejné barvy',
    render: () => ({
        setup: () => () =>
            listOf({
                vests: [1, 2, 3, 4].map((num) => vest(num)),
                players: {
                    1: player({ name: 'Alpha', team: 0 }),
                    2: player({ name: 'Alpha', team: 0 }),
                    3: player({ name: 'Golf', team: 0 }),
                    4: player({ name: 'Golf', team: 0 }),
                },
                links: {
                    1: { color: '#f58231', hash: 11 },
                    2: { color: '#f58231', hash: 11 },
                    3: { color: '#f58231', hash: 22 },
                    4: { color: '#f58231', hash: 22 },
                },
            }),
    }),
};
