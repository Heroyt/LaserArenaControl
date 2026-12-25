import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, row, stack, themes } from '../../stories/lac';
import badges from '../../stories/today/badges.png';
import AppBadge from './AppBadge.vue';

const badge = (tone: 'ok' | 'check' | 'bad' | 'out', text: string) => h(AppBadge, { tone }, () => text);
const summary = () =>
    row(
        [badge('bad', '1 × Řešit hned'), badge('check', '1 × Zkontrolovat'), badge('out', '1 × Mimo provoz'), badge('ok', '17 × V pořádku')],
        '0.5rem',
    );

const meta = { title: 'LAC/Vesty/AppBadge' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() => stack([summary(), badge('check', 'Velmi dlouhý popisek stavu, který se nezalamuje'), badge('bad', 'Sofort lösen')])),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Souhrn stavů nad tabulkou', [{ src: badges, scale: 2 }], summary) }),
};
