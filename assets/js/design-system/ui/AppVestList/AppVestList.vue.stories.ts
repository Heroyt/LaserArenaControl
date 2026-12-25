import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, inLanguage, stack, teams, themes } from '../../stories/lac';
import type { PackSign, PlayerEntry, PlayerSuggestion, Vest } from '../gameTypes';
import AppVestList, { type VestRowError } from './AppVestList.vue';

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
const found: PlayerSuggestion[] = [
    { code: '9-TST01', name: 'Alpha Test' },
    { code: '9-TST02', name: 'Alpine' },
];

/** A list that keeps its own players, so that typing, swapping and the vest status work in the Storybook. */
const listOf = (options: {
    vests: ListVest[];
    players: Record<number, PlayerEntry>;
    errors?: Record<number, VestRowError>;
    links?: Record<number, string>;
    packs?: Record<number, PackSign>;
    solo?: boolean;
    width?: string;
}) =>
    h({
        setup() {
            const vests = ref(options.vests);
            const players = ref({ ...options.players });
            const suggestions = ref<{ vest: number; players: PlayerSuggestion[] } | null>(null);
            const said = ref('');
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
                        onClear: (num: number) => (players.value = { ...players.value, [num]: player() }),
                        onSwap: (from: number, to: number) => {
                            players.value = { ...players.value, [from]: players.value[to] ?? player(), [to]: players.value[from] ?? player() };
                            said.value = `prohozeno ${from} a ${to}`;
                        },
                        onSearch: (num: number) => (said.value = `hledat hráče pro vestu ${num}`),
                        onQuery: (num: number, text: string) =>
                            (suggestions.value = {
                                vest: num,
                                players: found.filter((item) => item.name.toLowerCase().startsWith(text.toLowerCase())),
                            }),
                        onPick: (num: number, item: PlayerSuggestion) => set(num, { name: item.name, registered: true }),
                        onVestStatus: (num: number, value: { status: Vest['status']; info: string }) =>
                            (vests.value = vests.value.map((item) => (item.num === num ? { ...item, ...value } : item))),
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
    errors: { 4: 'missing-team' as const },
    links: { 5: '#f58231', 6: '#f58231' },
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
export const Stavy: Story = {
    name: 'Chyby, propojení a sólo',
    render: () => ({
        setup: () => () =>
            themes(
                () =>
                    stack(
                        [
                            caption('Aspoň dva hráči (chyba blokuje nahrání)'),
                            h('div', { style: { paddingBlockStart: '3rem' } }, [
                                listOf({ vests: [vest(1), vest(2)], players: {}, errors: { 1: 'no-players' } }),
                            ]),
                            caption('Aspoň dva týmy'),
                            h('div', { style: { paddingBlockStart: '3rem' } }, [
                                listOf({ vests: [vest(1)], players: { 1: player({ name: 'Alpha', team: 0 }) }, errors: { 1: 'one-team' } }),
                            ]),
                            caption('Dvě skupiny propojených hráčů: kromě barvy je rozliší číslo'),
                            listOf({
                                vests: [1, 2, 3, 4].map((num) => vest(num)),
                                players: {
                                    1: player({ name: 'Golf', team: 0 }),
                                    2: player({ name: 'Golf', team: 0 }),
                                    3: player({ name: 'India', team: 2 }),
                                    4: player({ name: 'India', team: 2 }),
                                },
                                links: { 1: '#e6194b', 2: '#e6194b', 3: '#4363d8', 4: '#4363d8' },
                            }),
                            caption('Mód bez týmů'),
                            listOf({ vests: [vest(1), vest(12)], players: { 1: player({ name: 'Alpha' }) }, solo: true }),
                            inLanguage('de_DE', () =>
                                h('div', { style: { paddingBlockStart: '4rem' } }, [
                                    listOf({ vests: [vest(2)], players: { 2: player({ name: 'Juliett' }) }, errors: { 2: 'missing-team' } }),
                                ]),
                            ),
                        ],
                        '0.75rem',
                    ),
                '44rem',
            ),
    }),
};

const press = async (canvas: HTMLElement, selector: string) => {
    await new Promise((resolve) => setTimeout(resolve, 100));
    canvas.querySelector<HTMLElement>(selector)!.click();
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
