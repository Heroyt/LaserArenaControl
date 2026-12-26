import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, onMounted, ref, shallowRef } from 'vue';
import { allPriceGroups, longName, opener, paymentFixture, priceGroups } from '../../stories/drawersData';
import { compare, darkPage, inLanguage, row, stack, storyFrame } from '../../stories/lac';
import todayPaid from '../../stories/today/group-detail-paid.png';
import today from '../../stories/today/group-detail.png';
import AppGroupDetail from './AppGroupDetail.vue';
import { cancelPaid, markPaid, setPriceGroup, type PaymentRow } from './payments';

/** The dialog with its own rows, changed the way the page changes them. */
const detail = (
    options: {
        priced?: boolean;
        rows?: PaymentRow[];
        name?: string;
        initially?: boolean;
        label?: string;
        selectAll?: boolean;
        ticked?: boolean;
    } = {},
) =>
    h(
        defineComponent({
            setup() {
                const priced = options.priced ?? true;
                const players = shallowRef(options.rows ?? paymentFixture(priced));
                const log = ref<string[]>([]);
                // Ticked as the dialog opens, not from a `play`: the axe scan would meet the buttons while they light up.
                if (options.ticked)
                    onMounted(() => setTimeout(() => document.querySelector<HTMLInputElement>('dialog[open] .app-group-detail__all input')?.click()));
                return () =>
                    stack([
                        opener(
                            options.label ?? 'Detail skupiny',
                            (open, set) =>
                                h(AppGroupDetail, {
                                    open,
                                    'onUpdate:open': set,
                                    name: options.name ?? 'Testers B',
                                    players: players.value,
                                    priceGroups: priced ? priceGroups : [],
                                    allPriceGroups: priced ? allPriceGroups : [],
                                    onPaid: (keys: string[]) => {
                                        players.value = markPaid(players.value, keys);
                                        log.value.push(`paid ${keys.join(',')}`);
                                    },
                                    onCancelPaid: (keys: string[]) => {
                                        players.value = cancelPaid(players.value, keys);
                                        log.value.push(`cancelPaid ${keys.join(',')}`);
                                    },
                                    onSetPriceGroup: (keys: string[], id: number) => {
                                        players.value = setPriceGroup(players.value, keys, id);
                                        log.value.push(`setPriceGroup ${keys.join(',')} ${id}`);
                                    },
                                    onPrint: () => log.value.push('print'),
                                    onClose: () => log.value.push('close'),
                                }),
                            options.initially,
                        ),
                        h('output', { 'data-log': '' }, log.value.join(' · ')),
                    ]);
            },
        }),
    );

const many: PaymentRow[] = Array.from({ length: 30 }, (_, i) => ({
    key: `p${i}`,
    name: i === 1 ? 'Maximiliána Dlouhatánská-Nejdelší z celé oslavy' : `Hráč ${i + 1}`,
    played: 3 + (i % 4),
    paid: i % 5 === 0 ? 3 + (i % 4) : 0,
    priceGroupId: (i % 3) + 1,
}));

const meta = { title: 'LAC/Nová hra/AppGroupDetail' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            row([
                detail({ label: 'Hráči s kategoriemi' }),
                detail({ label: 'Bez cenových kategorií', priced: false }),
                detail({ label: 'Dlouhý seznam a jména', rows: many, name: longName }),
                detail({ label: 'Bez hráčů', rows: [], name: 'Nová skupina' }),
                inLanguage('de_DE', () => detail({ label: 'Deutsch' })),
            ]),
    }),
};
export const Otevreny: Story = { name: 'Otevřený', render: () => ({ setup: () => () => detail({ initially: true }) }) };
export const Vybrani: Story = {
    name: 'Vybraní hráči a součet',
    render: () => ({ setup: () => () => detail({ initially: true, ticked: true }) }),
};
export const Dlouhy: Story = {
    name: 'Dlouhý seznam a jména',
    render: () => ({ setup: () => () => detail({ initially: true, rows: many, name: longName }) }),
};
export const Tmavy: Story = {
    name: 'Tmavý',
    render: () => ({ setup: () => () => darkPage(() => detail({ initially: true, ticked: true })) }),
};
export const Nemecky: Story = {
    name: 'Německy',
    render: () => ({ setup: () => () => inLanguage('de_DE', () => detail({ initially: true })) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            stack([
                compare('Vybraní hráči', [{ src: today, scale: 1 }], () =>
                    storyFrame('lac-nová-hra-appgroupdetail--vybrani', 1200, 960, 'Nový detail s výběrem'),
                ),
                compare('Zaplaceno', [{ src: todayPaid, scale: 1 }], () =>
                    storyFrame('lac-nová-hra-appgroupdetail--zaplaceno', 1200, 720, 'Nový detail po zaplacení'),
                ),
            ]),
    }),
};
export const Zaplaceno: Story = {
    render: () => ({
        setup: () => () =>
            detail({
                initially: true,
                rows: markPaid(
                    paymentFixture(),
                    paymentFixture().map((r) => r.key),
                ),
            }),
    }),
};
