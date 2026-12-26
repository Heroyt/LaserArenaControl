import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare } from '../../stories/lac';
import today from '../../stories/today/setup-help.png';
import AppHelpButton from './AppHelpButton.vue';

const one = () =>
    h({
        setup() {
            const count = ref(0);
            return () =>
                h('div', { style: { position: 'relative', transform: 'translateZ(0)', inlineSize: '12rem', blockSize: '6rem' } }, [
                    h(AppHelpButton, { onOpen: () => count.value++ }),
                    h('p', { role: 'status', style: { margin: 0, paddingInlineStart: '6rem' } }, `otevřeno ${count.value}×`),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppHelpButton' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => one() }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Nápověda', [{ src: today, scale: 2 }], () => one()) }),
};
