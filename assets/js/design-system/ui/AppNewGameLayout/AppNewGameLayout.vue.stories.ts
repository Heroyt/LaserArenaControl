import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, inLanguage, stack, storyFrame } from '../../stories/lac';
import { NewGamePage } from '../../stories/newGamePage';
import todayUpright from '../../stories/today/setup-page-834.png';
import type { DrawerId } from '../gameTypes';
import AppNewGameLayout from './AppNewGameLayout.vue';

const meta = { title: 'LAC/Nová hra/Rozvržení', parameters: { layout: 'fullscreen' } } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

/** The whole page in its window, as staff see it. */
const page =
    (options: { playing?: boolean; drawer?: DrawerId; notice?: boolean; dark?: boolean } = {}) =>
    () =>
        h(NewGamePage, {
            shell: true,
            playing: options.playing ?? true,
            drawer: options.drawer ?? null,
            notice: options.notice ?? false,
            dark: options.dark ?? false,
        });

export const Stranka: Story = { name: 'Celá stránka během hry', render: () => ({ setup: () => page() }) };
export const StrankaPredHrou: Story = {
    name: 'Celá stránka před hrou, s upozorněním na sady',
    render: () => ({ setup: () => page({ playing: false, notice: true }) }),
};
export const StrankaPripravene: Story = { name: 'Celá stránka: připravené hry', render: () => ({ setup: () => page({ drawer: 'prepared' }) }) };
export const StrankaSkupiny: Story = { name: 'Celá stránka: skupiny', render: () => ({ setup: () => page({ drawer: 'groups' }) }) };
export const StrankaStoly: Story = { name: 'Celá stránka: stoly', render: () => ({ setup: () => page({ drawer: 'tables' }) }) };
export const StrankaTmava: Story = { name: 'Celá stránka tmavě', render: () => ({ setup: () => page({ notice: true, dark: true }) }) };
export const StrankaNemecka: Story = {
    name: 'Celá stránka německy',
    render: () => ({ setup: () => () => inLanguage('de_DE', () => page({ notice: true })()) }),
};

/** The page at a screen's size: during a game, and with one side panel open. */
const screen = (width: number, height: number, story: string, open: string, openStory: string) => () =>
    h('div', { style: { padding: '1rem' } }, [
        stack([
            caption(`Během hry, okno ${width} × ${height}`),
            storyFrame(`lac-nová-hra-rozvržení--${story}`, width, height, `Stránka ${width} px`),
            caption(open),
            storyFrame(`lac-nová-hra-rozvržení--${openStory}`, width, height, `Stránka ${width} px se zásuvkou`),
        ]),
    ]);

export const Vyska834: Story = {
    name: '834 px (iPad na výšku)',
    render: () => ({ setup: () => screen(834, 1112, 'stranka', 'Otevřené skupiny', 'stranka-skupiny') }),
};
export const Sirka1180: Story = {
    name: '1180 px (iPad na šířku)',
    render: () => ({ setup: () => screen(1180, 820, 'stranka', 'Otevřené stoly', 'stranka-stoly') }),
};
export const Sirka1366: Story = {
    name: '1366 px',
    render: () => ({ setup: () => screen(1366, 1024, 'stranka', 'Otevřené připravené hry', 'stranka-pripravene') }),
};
export const Sirka1600: Story = {
    name: '1600 px',
    render: () => ({ setup: () => screen(1600, 1000, 'stranka', 'Otevřené skupiny', 'stranka-skupiny') }),
};
export const Sirka1600Tmave: Story = {
    name: '1600 px tmavě',
    render: () => ({
        setup: () => () =>
            h('div', { style: { padding: '1rem' } }, [storyFrame('lac-nová-hra-rozvržení--stranka-tmava', 1600, 1000, '1600 px tmavě')]),
    }),
};
export const Nemecky834: Story = {
    name: '834 px německy',
    render: () => ({
        setup: () => () =>
            h('div', { style: { padding: '1rem' } }, [storyFrame('lac-nová-hra-rozvržení--stranka-nemecka', 834, 1112, '834 px německy')]),
    }),
};
export const Uzke: Story = {
    name: '320 px',
    render: () => ({ setup: () => screen(320, 700, 'stranka-pred-hrou', 'Otevřené připravené hry', 'stranka-pripravene') }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově na 834 px',
    render: () => ({
        setup: () => () =>
            h('div', { style: { display: 'flex', gap: '2rem', alignItems: 'flex-start', padding: '1rem' } }, [
                h('div', [caption('Dnes (dva sloupce, vesty 459 px)'), h('img', { src: todayUpright, alt: 'Dnešní vzhled', width: 834 })]),
                h('div', [
                    caption('Nově (vesty přes celou šířku)'),
                    storyFrame('lac-nová-hra-rozvržení--stranka-pred-hrou', 834, 1194, 'Nová stránka'),
                ]),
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
