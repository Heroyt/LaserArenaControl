import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { opener } from '../../stories/drawersData';
import { compare, darkPage, inLanguage, row, storyFrame } from '../../stories/lac';
import today from '../../stories/today/drawer-help.png';
import AppHelpDrawer from './AppHelpDrawer.vue';

const help = (initially = false, label = 'Otevřít nápovědu') =>
    opener(label, (open, set) => h(AppHelpDrawer, { open, 'onUpdate:open': set }), initially);

const meta = { title: 'LAC/Nová hra/AppHelpDrawer' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = { render: () => ({ setup: () => () => row([help(), inLanguage('de_DE', () => help(false, 'Deutsch'))]) }) };
export const Otevrena: Story = { name: 'Otevřená', render: () => ({ setup: () => () => help(true) }) };
export const Tmava: Story = { name: 'Tmavá', render: () => ({ setup: () => () => darkPage(() => help(true)) }) };
export const Nemecka: Story = { name: 'Německá', render: () => ({ setup: () => () => inLanguage('de_DE', () => help(true)) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Nápověda', [{ src: today, scale: 1 }], () => storyFrame('lac-nová-hra-apphelpdrawer--otevrena', 648, 860, 'Nová nápověda')),
    }),
};
