import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, row, stack, themes } from '../../stories/lac';
import timer from '../../stories/today/timer.png';
import AppGameTimer from './AppGameTimer.vue';

const time = (props: { seconds: number | null; size?: 'bar' | 'panel' | 'screen'; label?: string }) => h(AppGameTimer, props);

const meta = { title: 'LAC/Hra/AppGameTimer' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    row([time({ seconds: 754 }), time({ seconds: 0 }), time({ seconds: null }), time({ seconds: 5999 })], '2rem'),
                    row(
                        [time({ seconds: 16, size: 'panel', label: 'Začátek za' }), time({ seconds: 612, size: 'panel', label: 'Do konce hry' })],
                        '2rem',
                    ),
                    time({ seconds: 481, size: 'screen' }),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Čas hry (v živém panelu)', [{ src: timer, scale: 1.25 }], () => time({ seconds: 16, size: 'panel', label: 'Začátek za' })),
    }),
};
