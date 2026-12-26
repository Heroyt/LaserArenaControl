import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { stack, themes } from '../../stories/lac';
import AppClearAll from './AppClearAll.vue';

const one = () =>
    h({
        setup() {
            const count = ref(0);
            return () => h('div', [h(AppClearAll, { onClear: () => count.value++ }), h('p', { role: 'status' }, `smazáno ${count.value}×`)]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppClearAll' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => themes(() => stack([one()])) }) };
