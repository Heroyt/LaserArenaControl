import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-mode.png';
import AppModeSelect from './AppModeSelect.vue';

export const modes = [
    { id: 1, label: 'Team deathmatch', description: 'Klasická týmová hra.' },
    { id: 2, label: 'Deathmatch', description: 'Každý hraje sám za sebe.' },
    { id: 3, label: 'Mód s opravdu dlouhým názvem pro zkoušku', description: '' },
    { id: 4, label: 'Barvičky', description: 'Po zásahu hráč přechází do týmu toho, kdo ho zasáhl, dokud na hřišti nezbude jediná barva.' },
];
const one = (start = 1) =>
    h({
        setup() {
            const mode = ref(start);
            return () =>
                h('div', { style: { inlineSize: '19.5rem', maxInlineSize: '100%' } }, [
                    h(AppModeSelect, {
                        modes,
                        modelValue: mode.value,
                        'onUpdate:modelValue': (v: number) => (mode.value = v),
                        onShuffle: () => (mode.value = (mode.value % modes.length) + 1),
                    }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppModeSelect', excludeStories: ['modes'] } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([one(), one(3), one(4), inLanguage('de_DE', () => one())])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Herní mód', [{ src: today, scale: 2 }], () => one()) }),
};
