import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today6 from '../../stories/today/setup-vest-bar-6.png';
import today from '../../stories/today/setup-vest-bar.png';
import AppMaxSkill from './AppMaxSkill.vue';

const one = (start: 3 | 6 = 3) =>
    h({
        setup() {
            const max = ref<3 | 6>(start);
            return () =>
                h('div', { style: { display: 'flex', inlineSize: '14.25rem' } }, [
                    h(AppMaxSkill, { modelValue: max.value, 'onUpdate:modelValue': (value: 3 | 6) => (max.value = value), style: { flex: 1 } }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppMaxSkill' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([one(), one(6), inLanguage('de_DE', () => one())])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Maximální herní úroveň',
                [
                    { src: today, scale: 2 },
                    { src: today6, scale: 2 },
                ],
                () => stack([one(), one(6)]),
            ),
    }),
};
