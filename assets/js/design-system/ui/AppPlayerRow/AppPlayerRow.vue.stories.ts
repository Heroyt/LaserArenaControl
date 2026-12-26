import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, compare, inLanguage, stack, teams, themes } from '../../stories/lac';
import broken from '../../stories/today/row-broken.png';
import packBad from '../../stories/today/row-pack-bad.png';
import red from '../../stories/today/row-red.png';
import vip from '../../stories/today/row-vip.png';
import type { PackSign, PlayerEntry, SkillLevel, Vest } from '../gameTypes';
import AppPlayerRow from './AppPlayerRow.vue';

const vest = (num: number, extra: Partial<Vest> = {}) => ({ num, type: 'vest' as const, status: 'ok' as const, info: '', ...extra });
const player = (extra: Partial<PlayerEntry> = {}): PlayerEntry => ({
    name: '',
    team: null,
    skill: 1,
    vip: false,
    birthday: false,
    registered: false,
    ...extra,
});
const sign = (severity: 'check' | 'bad'): PackSign => ({
    severity,
    battery: true,
    label: 'Sada',
    reasons: [{ text: 'Neposlala výsledky (baterie naposledy 2 z 9).', hint: 'Před další hrou ji nabijte.' }],
});

/** A row that keeps its own player, so that the controls work in the Storybook. */
const rowOf = (props: Record<string, unknown> & { vest: ReturnType<typeof vest>; player: PlayerEntry }) =>
    h({
        setup() {
            const state = ref(props.player);
            return () =>
                h('div', { style: { inlineSize: '40.5rem', maxInlineSize: '100%' } }, [
                    h(AppPlayerRow, {
                        teams,
                        ...props,
                        player: state.value,
                        onUpdate: (patch: Partial<PlayerEntry>) => (state.value = { ...state.value, ...patch }),
                        onClear: () => (state.value = player()),
                        onStepSkill: (step: number) => {
                            const max = props.maxSkill === 6 ? 6 : 3;
                            state.value = { ...state.value, skill: (((state.value.skill - 1 + step + max) % max) + 1) as SkillLevel };
                        },
                        onAssignTeam: (team: PlayerEntry['team']) => (state.value = { ...state.value, team }),
                    }),
                ]);
        },
    });

const meta = { title: 'LAC/Hra/AppPlayerRow' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack(
                    [
                        caption('Prázdná vesta a zbraň'),
                        rowOf({ vest: vest(2), player: player() }),
                        rowOf({ vest: vest(12, { type: 'gun' }), player: player() }),
                        caption('Hráč s týmem, registrovaný hráč (tučně), VIP, narozeniny'),
                        rowOf({ vest: vest(1), player: player({ name: 'Alpha', team: 0 }) }),
                        rowOf({ vest: vest(2), player: player({ name: 'Bravo', team: 1, registered: true, vip: true }) }),
                        rowOf({ vest: vest(5), player: player({ name: 'Echo', team: 4, birthday: true }) }),
                        caption('Úrovně 1 až 6'),
                        ...([1, 2, 3, 4, 5, 6] as const).map((skill) =>
                            rowOf({ vest: vest(skill), player: player({ name: `Úroveň ${skill}`, skill }), maxSkill: 6 }),
                        ),
                        caption('Propojený hráč, cíl přetažení'),
                        rowOf({ vest: vest(7), player: player({ name: 'Golf', team: 2 }), linkColor: '#ff922b' }),
                        rowOf({ vest: vest(8), player: player({ name: 'Hotel', team: 2 }), target: true }),
                        caption('Bez týmů: hráč se jménem má barvu, se kterou se nahraje, prázdná vesta ne; bez VIP'),
                        rowOf({ vest: vest(9), player: player({ name: 'India', team: 2 }), solo: true, hideVip: true }),
                        rowOf({ vest: vest(10), player: player(), solo: true, hideVip: true }),
                        rowOf({
                            vest: vest(3, { status: 'playable', info: 'Testovací poznámka' }),
                            player: player({ name: 'Papa', team: 2 }),
                            solo: true,
                            pack: sign('bad'),
                        }),
                        rowOf({
                            vest: vest(18, { type: 'gun', status: 'broken' }),
                            player: player({ name: 'Romeo', team: 0 }),
                            solo: true,
                            pack: sign('check'),
                        }),
                        caption('Stav vesty a sada'),
                        rowOf({ vest: vest(3, { status: 'playable', info: 'Testovací poznámka' }), player: player({ name: 'Charlie', team: 2 }) }),
                        rowOf({ vest: vest(18, { type: 'gun', status: 'broken' }), player: player() }),
                        rowOf({ vest: vest(4), player: player({ name: 'Delta', team: 3 }), pack: sign('check') }),
                        rowOf({ vest: vest(6), player: player({ name: 'Foxtrot' }), pack: sign('bad') }),
                        caption('Zvednutý hráč (přesouvá se), dvě skupiny propojených'),
                        rowOf({ vest: vest(10), player: player({ name: 'Kilo', team: 1 }), grabbed: true }),
                        rowOf({ vest: vest(11), player: player({ name: 'Lima', team: 0 }), linkColor: '#e6194b', linkGroup: 1 }),
                        rowOf({ vest: vest(12), player: player({ name: 'Mike', team: 2 }), linkColor: '#4363d8', linkGroup: 2 }),
                        caption('Upozornění, které nahrání nebrání'),
                        h('div', { style: { paddingBlockStart: '2.5rem' } }, [
                            rowOf({
                                vest: vest(4),
                                player: player({ name: 'November' }),
                                error: 'Hráč nemá tým, do hry se nenahraje.',
                                errorTone: 'warning',
                            }),
                        ]),
                        caption('Chyba a dlouhé jméno'),
                        h('div', { style: { paddingBlockStart: '2.5rem' } }, [
                            rowOf({ vest: vest(2), player: player({ name: 'Bravo' }), error: 'Hráči musíte přiřadit tým.' }),
                        ]),
                        rowOf({ vest: vest(20), player: player({ name: 'WWWWWWWWWWWW', team: 5 }) }),
                        inLanguage('de_DE', () =>
                            h('div', { style: { paddingBlockStart: '3rem' } }, [
                                rowOf({ vest: vest(2), player: player({ name: 'Juliett' }), error: 'Sie müssen dem Spieler ein Team zuweisen.' }),
                            ]),
                        ),
                        caption('Úzký řádek (telefon, tablet): týmy sbalené'),
                        h('div', { style: { inlineSize: '23rem', maxInlineSize: '100%' } }, [
                            rowOf({ vest: vest(1), player: player({ name: 'Alpha', team: 0 }) }),
                        ]),
                    ],
                    '0.5rem',
                ),
            ),
    }),
};
export const MnohoRadku: Story = {
    name: 'Dvacet řádků',
    render: () => ({
        setup: () => () =>
            stack(
                Array.from({ length: 20 }, (_, i) =>
                    rowOf({
                        vest: vest(i + 1, i >= 11 ? { type: 'gun' } : {}),
                        player: player(i < 6 ? { name: `Hráč ${i + 1}`, team: (i % 3) as 0 | 1 | 2 } : {}),
                    }),
                ),
                '0.25rem',
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Řádek hráče',
                [
                    { src: red, scale: 2 },
                    { src: vip, scale: 2 },
                    { src: broken, scale: 2 },
                    { src: packBad, scale: 2 },
                ],
                () =>
                    stack(
                        [
                            rowOf({ vest: vest(1), player: player({ name: 'Alpha', team: 0 }) }),
                            rowOf({ vest: vest(4), player: player({ name: 'Delta', team: 3, skill: 4 }), maxSkill: 6 }),
                            rowOf({ vest: vest(18, { type: 'gun', status: 'broken' }), player: player() }),
                            rowOf({ vest: vest(6), player: player({ name: 'Foxtrot', team: 5, skill: 6 }), maxSkill: 6, pack: sign('bad') }),
                        ],
                        '0.5rem',
                    ),
            ),
    }),
};

export const RadekSUpozornenim: Story = {
    name: 'Řádek s upozorněním',
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack(
                    [
                        rowOf({ vest: vest(5), player: player({ name: 'Echo', team: 4 }) }),
                        rowOf({ vest: vest(6), player: player({ name: 'Foxtrot', team: 5 }), pack: sign('bad') }),
                        rowOf({ vest: vest(7), player: player() }),
                        rowOf({ vest: vest(8), player: player(), pack: sign('bad') }),
                    ],
                    '0.5rem',
                ),
            ),
    }),
};

/** The widths the vest column has: today's page on an iPad (portrait 459 px, landscape 619 px), desktop, and a full-width portrait. */
const sections: [number, string][] = [
    [459, 'iPad na výšku (810–834 px), dnešní dvousloupcové rozvržení'],
    [550, 'obrazovka 1366 px'],
    [619, 'iPad na šířku (1024–1194 px)'],
    [640, 'počítač 1600 px'],
    [700, 'širší sekce'],
    [780, 'sekce přes celou šířku na výšku (834 px)'],
];
export const SirkySekce: Story = {
    name: 'Šířky sekce',
    render: () => ({
        setup: () => () =>
            stack(
                sections.map(([width, label]) =>
                    stack(
                        [
                            caption(`${width} px: ${label}`),
                            h('div', { style: { inlineSize: `${width}px` }, 'data-section': String(width) }, [
                                h(AppPlayerRow, { teams, vest: vest(1), player: player({ name: 'Maximilián', team: 0 }) }),
                            ]),
                        ],
                        '0.25rem',
                    ),
                ),
                '1rem',
            ),
    }),
};
