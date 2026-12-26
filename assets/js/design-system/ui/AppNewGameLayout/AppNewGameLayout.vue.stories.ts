import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, darkPage, inLanguage } from '../../stories/lac';
import { NewGamePage } from '../../stories/newGamePage';
import todayUpright from '../../stories/today/setup-page-834.png';
import AppNewGameLayout from './AppNewGameLayout.vue';

/** A frame as wide as the window of that screen, with the page's content width inside (StaffLayout's steps). */
const frame = (window: number, content: number, page = () => h(NewGamePage)) =>
    h('div', { style: { inlineSize: `${window}px`, paddingBlock: '1rem', paddingInline: `${(window - content) / 2}px`, boxSizing: 'border-box' } }, [
        page(),
    ]);

const meta = { title: 'LAC/Nová hra/Rozvržení', parameters: { layout: 'fullscreen' } } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Vyska834: Story = { name: '834 px (iPad na výšku)', render: () => ({ setup: () => () => frame(834, 696) }) };
export const Sirka1180: Story = { name: '1180 px (iPad na šířku)', render: () => ({ setup: () => () => frame(1180, 936) }) };
export const Sirka1366: Story = { name: '1366 px', render: () => ({ setup: () => () => frame(1366, 1116) }) };
export const Sirka1600: Story = { name: '1600 px', render: () => ({ setup: () => () => frame(1600, 1296) }) };
export const Sirka1600Tmave: Story = { name: '1600 px tmavě', render: () => ({ setup: () => () => darkPage(() => frame(1600, 1296)) }) };
export const Nemecky834: Story = {
    name: '834 px německy',
    render: () => ({ setup: () => () => inLanguage('de_DE', () => frame(834, 696)) }),
};
export const Uzke: Story = { name: '320 px', render: () => ({ setup: () => () => frame(320, 296) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově na 834 px',
    render: () => ({
        setup: () => () =>
            h('div', { style: { display: 'flex', gap: '2rem', alignItems: 'flex-start' } }, [
                h('div', [caption('Dnes (dva sloupce, vesty 459 px)'), h('img', { src: todayUpright, alt: 'Dnešní vzhled', width: 834 })]),
                h('div', [caption('Nově (vesty přes celou šířku)'), frame(834, 696)]),
            ]),
    }),
};
export const JenSystemAVesty: Story = {
    name: 'Jen systém a vesty',
    render: () => ({
        setup: () => () =>
            h('div', { style: { inlineSize: '296px' } }, [
                h(AppNewGameLayout, null, {
                    system: () => h('div', { style: { blockSize: '2rem' } }, 'Systém'),
                    vests: () => h('div', { style: { blockSize: '2rem' } }, 'Vesty'),
                }),
            ]),
    }),
};
