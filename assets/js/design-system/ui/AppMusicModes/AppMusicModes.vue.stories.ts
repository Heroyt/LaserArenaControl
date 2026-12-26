import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref } from 'vue';
import doom from '../../../../icons/music/doom.png';
import { cards, opener } from '../../stories/drawersData';
import { compare, darkPage, inLanguage, row, stack, storyFrame } from '../../stories/lac';
import today from '../../stories/today/music-modes.png';
import AppMusicModes, { type MusicCard } from './AppMusicModes.vue';

const overview = (options: { cards?: MusicCard[]; initially?: boolean; label?: string } = {}) =>
    h(
        defineComponent({
            setup() {
                const log = ref<string[]>([]);
                return () =>
                    stack([
                        opener(
                            options.label ?? 'Přehled hudby',
                            (open, set) =>
                                h(AppMusicModes, {
                                    open,
                                    'onUpdate:open': set,
                                    cards: options.cards ?? cards,
                                    onPickGroup: (name: string) => log.value.push(`pickGroup ${name}`),
                                    onPickMode: (id: number) => log.value.push(`pickMode ${id}`),
                                }),
                            options.initially,
                        ),
                        h('output', { 'data-log': '' }, log.value.join(' · ')),
                    ]);
            },
        }),
    );

const meta = { title: 'LAC/Nová hra/AppMusicModes' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            row([overview(), overview({ label: 'Žádná hudba', cards: [] }), inLanguage('de_DE', () => overview({ label: 'Deutsch' }))]),
    }),
};
export const Otevreny: Story = { name: 'Otevřený', render: () => ({ setup: () => () => overview({ initially: true }) }) };
export const Tmavy: Story = { name: 'Tmavý', render: () => ({ setup: () => () => darkPage(() => overview({ initially: true })) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Přehled hudebních módů', [{ src: today, scale: 1 }], () =>
                storyFrame('lac-nová-hra-appmusicmodes--otevreny', 1176, 974, 'Nový přehled'),
            ),
    }),
};
export const Karty: Story = {
    name: 'Karty s obrázky PNG a SVG a bez obrázku',
    render: () => ({
        setup: () => () =>
            overview({
                cards: [
                    { name: 'Obrázek PNG', icon: doom, modes: [{ id: 1, name: 'Obrázek PNG' }] },
                    { name: 'Nenačtený', icon: 'missing.png', modes: [{ id: 2, name: 'Nenačtený' }] },
                    cards[1]!,
                    { ...cards[0]!, icon: doom },
                ],
            }),
    }),
};
