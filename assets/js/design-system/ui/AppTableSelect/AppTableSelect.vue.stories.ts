import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-vest-bar.png';
import AppTableSelect from './AppTableSelect.vue';

const tables = [
    { id: 1, name: 'Stůl 1', groupId: null },
    { id: 2, name: 'Stůl 2', groupId: 7 },
    { id: 3, name: 'Velký stůl u okna v zadní místnosti', groupId: null },
];
const one = (start: number | null = null) =>
    h({
        setup() {
            const table = ref(start);
            return () =>
                h('div', { style: { inlineSize: '7.75rem' } }, [
                    h(AppTableSelect, { tables, modelValue: table.value, 'onUpdate:modelValue': (v: number | null) => (table.value = v) }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppTableSelect' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([one(), one(2), one(3), inLanguage('de_DE', () => one())])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Stůl', [{ src: today, scale: 2 }], () => one()) }),
};
