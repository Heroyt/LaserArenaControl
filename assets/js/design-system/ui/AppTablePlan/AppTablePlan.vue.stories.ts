import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref, shallowRef, type PropType } from 'vue';
import { logged, tables, tablesLong } from '../../stories/drawersData';
import { caption, compare, inLanguage, panel, stack, themes } from '../../stories/lac';
import today from '../../stories/today/drawer-tables.png';
import type { PlanTable } from '../gameTypes';
import AppTablePlan from './AppTablePlan.vue';

/** A plan that keeps its own choice, as the page does. One definition, so that a re-render keeps the sample's state. */
const Plan = defineComponent({
    props: {
        items: { type: Array as PropType<PlanTable[]>, required: true },
        selected: { type: [Number, null] as PropType<number | null>, default: null },
        log: { type: Function as PropType<(entry: string) => void>, default: () => {} },
    },
    setup(props) {
        const chosen = ref<number | null>(props.selected);
        const current = shallowRef(props.items);
        return () =>
            h(AppTablePlan, {
                tables: current.value,
                selected: chosen.value,
                onSelect: (id: number) => {
                    chosen.value = id;
                    props.log(`select ${id}`);
                },
                onLoad: (id: number) => props.log(`load ${id}`),
                onClean: (id: number) => {
                    current.value = current.value.map((table) => (table.id === id ? { ...table, groupId: null } : table));
                    props.log(`clean ${id}`);
                },
            });
    },
});
const plan = (items: PlanTable[] = tables, selected: number | null = null, log?: (entry: string) => void) =>
    h(Plan, { items, selected, ...(log ? { log } : {}) });

const meta = { title: 'LAC/Nová hra/AppTablePlan' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Volné, obsazené, vybraný obsazený'),
                    panel('50rem', plan(tables, 11)),
                    caption('Úzký panel: seznam v pořadí plánku'),
                    panel('17rem', plan(tables, 3)),
                    caption('Dlouhý název, deset sloupců'),
                    panel('50rem', plan(tablesLong)),
                    caption('Žádný stůl'),
                    panel('25rem', plan([])),
                    caption('Německy'),
                    inLanguage('de_DE', () => panel('50rem', plan(tables.slice(0, 2)))),
                ]),
            ),
    }),
};
export const Udalosti: Story = {
    name: 'Události',
    render: () => ({ setup: () => () => logged((log) => panel('50rem', plan(tables, null, log))) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Stoly', [{ src: today, scale: 1 }], () => h('div', { style: { inlineSize: '50rem' } }, [plan()])) }),
};
