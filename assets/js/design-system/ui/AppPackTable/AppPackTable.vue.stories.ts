import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import row18 from '../../stories/today/pack-row-18.png';
import row2 from '../../stories/today/pack-row-2.png';
import row5 from '../../stories/today/pack-row-5.png';
import row9 from '../../stories/today/pack-row-9.png';
import AppPackTable from './AppPackTable.vue';
import type { PackRow } from './types';

const pack = (num: number, extra: Partial<PackRow> = {}): PackRow => ({
    id: num,
    num,
    type: 'vest',
    severity: 'ok',
    severityLabel: 'V pořádku',
    reasons: [],
    info: '',
    status: 'ok',
    level: 8,
    empty: false,
    history: [],
    lost: 0,
    dropouts: 0,
    lastContact: '25. 12. 12:54',
    repair: null,
    service: [],
    chargeable: false,
    ...extra,
});
const rows: PackRow[] = [
    pack(2, {
        severity: 'bad',
        severityLabel: 'Řešit hned',
        reasons: [{ text: 'Baterie 2 z 9 (v 17:29).', hint: 'Před hrou ji nabijte, nebo vezměte jinou.' }],
        level: 2,
        empty: true,
        history: [8, 6, 4, 2],
        lastContact: '25. 12. 17:29',
        chargeable: true,
        service: ['Baterie 1. 3. 2026'],
    }),
    pack(5, {
        severity: 'check',
        severityLabel: 'Zkontrolovat',
        reasons: [{ text: 'Baterie 7 z 9 (v 17:29).', hint: 'Nabijte ji před hrou.' }],
        level: 7,
        history: [9, 8, 7],
        lost: 3,
        lastContact: '25. 12. 17:29',
        chargeable: true,
        repair: { date: '20. 12. 2026', parts: 'Baterie, Kabel / nabíjení', note: 'Vyměněný kabel a nová baterie' },
    }),
    pack(18, {
        type: 'gun',
        severity: 'out',
        severityLabel: 'Mimo provoz',
        reasons: [{ text: 'Ručně označená jako nefunkční.', hint: '' }],
        info: 'Testovací poznámka',
        status: 'broken',
        level: null,
        lastContact: null,
    }),
    pack(9, { status: 'playable', info: 'Poškrábaný kryt', lastContact: '25. 12. 17:29' }),
];
/** The server writes these texts in the arena's language; the sample has them in German. */
const german: PackRow[] = [
    {
        ...rows[0]!,
        severityLabel: 'Sofort lösen',
        reasons: [{ text: 'Akku 2 von 9 (nach dem Spiel um 12:54).', hint: 'Vor dem Spiel aufladen oder eine andere nehmen.' }],
        service: ['Akku 1. 3. 2026'],
    },
    {
        ...rows[1]!,
        severityLabel: 'Prüfen',
        reasons: [{ text: 'Schaltete sich im Spiel wiederholt ab (2×).', hint: 'Akkukontakte, Kabel und Netzteil prüfen.' }],
        repair: { date: '20. 12. 2026', parts: 'Akku, Kabel / Laden', note: 'Kabel und Akku getauscht' },
        service: [],
    },
];
const table = (items: PackRow[], width = '72rem') =>
    h('div', { style: { inlineSize: width, maxInlineSize: '100%' } }, [h(AppPackTable, { rows: items, levels: true, contacts: true })]);
const all = () => stack([table(rows), table(rows.slice(0, 2), '26rem'), inLanguage('de_DE', () => table(german))]);

const meta = { title: 'LAC/Vesty/AppPackTable' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => themes(all, '74rem') }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Tabulka stavu vest',
                [
                    { src: row2, scale: 2 },
                    { src: row5, scale: 2 },
                    { src: row18, scale: 2 },
                    { src: row9, scale: 2 },
                ],
                () => table(rows, '82.5rem'),
            ),
    }),
};
