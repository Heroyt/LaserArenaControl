import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-gates.png';
import AppGatesButtons from './AppGatesButtons.vue';

const one = () =>
    h({
        setup() {
            const said = ref('');
            return () =>
                h('div', [
                    h(AppGatesButtons, { onStart: () => (said.value = 'zapnout'), onStop: () => (said.value = 'vypnout') }),
                    h('p', { role: 'status', style: { margin: 0 } }, said.value),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppGatesButtons' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => themes(() => stack([one(), inLanguage('de_DE', () => one())])) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Brány', [{ src: today, scale: 1.25 }], () => one()) }),
};
