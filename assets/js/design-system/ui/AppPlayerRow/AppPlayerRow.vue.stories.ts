import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, compare, inLanguage, readable, readableThemes, stack, teams, themes } from '../../stories/lac';
import broken from '../../stories/today/row-broken.png';
import packBad from '../../stories/today/row-pack-bad.png';
import red from '../../stories/today/row-red.png';
import vip from '../../stories/today/row-vip.png';
import type { PackSign, PlayerEntry, Vest } from '../gameTypes';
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
    reasons: [{ text: 'Vesta 6 neposlala výsledky.', hint: 'Před další hrou ji nabijte.' }],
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
                        caption('Propojený hráč, cíl přetažení, bez týmů, bez VIP'),
                        rowOf({ vest: vest(7), player: player({ name: 'Golf', team: 2 }), linkColor: '#ff922b' }),
                        rowOf({ vest: vest(8), player: player({ name: 'Hotel', team: 2 }), target: true }),
                        rowOf({ vest: vest(9), player: player({ name: 'India' }), solo: true, hideVip: true }),
                        caption('Stav vesty a sada'),
                        rowOf({ vest: vest(3, { status: 'playable', info: 'Testovací poznámka' }), player: player({ name: 'Charlie', team: 2 }) }),
                        rowOf({ vest: vest(18, { type: 'gun', status: 'broken' }), player: player() }),
                        rowOf({ vest: vest(4), player: player({ name: 'Delta', team: 3 }), pack: sign('check') }),
                        rowOf({ vest: vest(6), player: player({ name: 'Foxtrot' }), pack: sign('bad') }),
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
                    { src: red, scale: 1.25 },
                    { src: vip, scale: 1.25 },
                    { src: broken, scale: 1.25 },
                    { src: packBad, scale: 1 },
                ],
                () =>
                    h('div', { style: { '--vest-number-inline-size': '5.75em' } }, [
                        stack(
                            [
                                rowOf({ vest: vest(1), player: player({ name: 'Alpha', team: 0 }), pack: sign('check') }),
                                rowOf({ vest: vest(4), player: player({ name: 'Delta', team: 3, vip: true }) }),
                                rowOf({ vest: vest(18, { type: 'gun', status: 'broken' }), player: player() }),
                                rowOf({ vest: vest(6), player: player({ name: 'Foxtrot' }), pack: sign('bad') }),
                            ],
                            '0.5rem',
                        ),
                    ]),
            ),
    }),
};

const vipRow = () => rowOf({ vest: vest(4), player: player({ name: 'Delta', team: 3, vip: true }) });
export const StavyCitelne: Story = {
    name: 'Stavy, čitelnější',
    render: () => ({
        setup: () => () =>
            readableThemes(() =>
                stack(
                    [
                        vipRow(),
                        rowOf({ vest: vest(6), player: player({ name: 'Foxtrot' }), pack: sign('bad') }),
                        rowOf({ vest: vest(2), player: player() }),
                    ],
                    '0.5rem',
                ),
            ),
    }),
};
export const Citelnejsi: Story = {
    name: 'Dnes | nově | čitelnější',
    render: () => ({ setup: () => () => compare('Zapnuté VIP', [{ src: vip, scale: 1.25 }], vipRow, () => readable(vipRow())) }),
};
