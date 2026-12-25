import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, row, stack, themes } from '../../stories/lac';
import empty from '../../stories/today/battery-empty.png';
import full from '../../stories/today/battery-full.png';
import AppBattery from './AppBattery.vue';

const battery = (level: number, extra: { empty?: boolean; history?: number[] } = {}) => h(AppBattery, { level, ...extra });
const today = () => stack([battery(2, { empty: true, history: [8, 6, 4, 2] }), battery(8)]);

const meta = { title: 'LAC/Vesty/AppBattery' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    row(
                        [0, 1, 3, 5, 7, 9].map((level) => battery(level, { empty: level <= 4 })),
                        '1.5rem',
                    ),
                    row([today(), battery(7, { history: [9, 9, 8, 7] })], '2rem'),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Baterie',
                [
                    { src: empty, scale: 2 },
                    { src: full, scale: 2 },
                ],
                today,
            ),
    }),
};
