import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, row, themes } from '../../stories/lac';
import today from '../../stories/today/setup-hidden-teams.png';
import AppHiddenTeams from './AppHiddenTeams.vue';

const one = (start = false) =>
    h({
        setup() {
            const on = ref(start);
            return () => h(AppHiddenTeams, { modelValue: on.value, 'onUpdate:modelValue': (v: boolean) => (on.value = v) });
        },
    });

const meta = { title: 'LAC/Nová hra/AppHiddenTeams' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => themes(() => row([one(), one(true), inLanguage('de_DE', () => one())])) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Skryté náhodné týmy (mód Barvičky)', [{ src: today, scale: 1.25 }], () => one(true)) }),
};
