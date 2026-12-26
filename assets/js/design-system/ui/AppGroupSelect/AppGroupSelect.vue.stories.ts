import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-vest-bar.png';
import type { GroupChoice } from '../gameTypes';
import AppGroupSelect from './AppGroupSelect.vue';

const groups = [
    { id: 4, name: 'Skupina 14:00' },
    { id: 5, name: 'Narozeninová oslava s velmi dlouhým názvem' },
];
const one = (start: GroupChoice = null) =>
    h({
        setup() {
            const group = ref<GroupChoice>(start);
            return () =>
                h('div', { style: { inlineSize: '10rem' } }, [
                    h(AppGroupSelect, {
                        groups,
                        customName: 'Skupina z tabletu',
                        modelValue: group.value,
                        'onUpdate:modelValue': (v: GroupChoice) => (group.value = v),
                    }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppGroupSelect' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () => themes(() => stack([one(), one('new'), one(5), one('new-custom'), inLanguage('de_DE', () => one())])),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Skupina', [{ src: today, scale: 2 }], () => one()) }),
};
