import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import thresholds from '../../stories/today/thresholds.png';
import AppThresholdForm from './AppThresholdForm.vue';

const form = (width: string, props: { empty?: number | null; busy?: boolean } = {}) =>
    h('div', { style: { inlineSize: width, maxInlineSize: '100%' } }, [h(AppThresholdForm, { charge: 7, empty: null, consoleLevel: 4, ...props })]);

const meta = { title: 'LAC/Vesty/AppThresholdForm' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(
                () => stack([form('60rem'), form('60rem', { empty: 3, busy: true }), form('22rem'), inLanguage('de_DE', () => form('60rem'))]),
                '64rem',
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Kdy upozornit na baterii', [{ src: thresholds, scale: 2 }], () => form('81rem')) }),
};
