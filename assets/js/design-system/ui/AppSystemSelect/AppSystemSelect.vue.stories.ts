import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-system-select.png';
import AppSystemSelect from './AppSystemSelect.vue';

const one = () =>
    h({
        setup() {
            const system = ref(2);
            return () =>
                h('div', { style: { inlineSize: '15rem' } }, [
                    h(AppSystemSelect, {
                        systems: [
                            { id: 1, name: 'Evo5' },
                            { id: 2, name: 'Evo6' },
                        ],
                        modelValue: system.value,
                        'onUpdate:modelValue': (value: number) => (system.value = value),
                    }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppSystemSelect' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => themes(() => stack([one()])) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Výběr systému (jen s více systémy)', [{ src: today, scale: 1.25 }], () => one()) }),
};
