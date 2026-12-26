import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-hide-results.png';
import AppHideResults from './AppHideResults.vue';

const one = (start = false) =>
    h({
        setup() {
            const on = ref(start);
            return () => h(AppHideResults, { modelValue: on.value, 'onUpdate:modelValue': (value: boolean) => (on.value = value) });
        },
    });

const meta = { title: 'LAC/Nová hra/AppHideResults' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([one(), one(true), inLanguage('de_DE', () => one())])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Skrýt výsledky', [{ src: today, scale: 2 }], () => one()) }),
};
