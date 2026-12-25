import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, compare, inLanguage, readable, readableThemes, row, stack, themes } from '../../stories/lac';
import clearAll from '../../stories/today/clear-all.png';
import printButtons from '../../stories/today/print-buttons.png';
import AppColorButton from './AppColorButton.vue';

const colors = ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'purple'] as const;
const button = (props: Record<string, unknown>, text?: string) => h(AppColorButton, props, text ? { default: () => text } : undefined);

const all = () =>
    stack([
        row(colors.map((color) => button({ color }, color))),
        caption('Obrysové'),
        row(colors.map((color) => button({ color, outline: true }, color))),
        caption('S ikonou a jen ikona'),
        row([
            button({ color: 'info', icon: 'print' }, '× 1'),
            button({ color: 'primary', icon: 'floppy-disk' }, 'Uložit'),
            button({ color: 'danger', icon: 'trash', label: 'Smazat vše' }),
            button({ color: 'info', icon: 'magnifying-glass', label: 'Vyhledat hráče' }),
        ]),
        caption('Velikosti'),
        row([button({ size: 's', outline: true, color: 'secondary' }, 'Skrýt'), button({ size: 'm' }, 'Střední'), button({ size: 'l' }, 'Velké')]),
    ]);

const states = () =>
    stack(
        (['success', 'danger', 'warning'] as const).map((color) =>
            row([
                button({ color }, 'Normální'),
                button({ color, class: 'pseudo-hover' }, 'Najetí'),
                button({ color, class: 'pseudo-focus' }, 'Fokus'),
                button({ color, disabled: true }, 'Vypnuto'),
                button({ color, loading: true }, 'Čeká'),
            ]),
        ),
    );

const meta = { title: 'LAC/Základ/AppColorButton' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([all(), caption('Stavy (najetí a fokus ukazuje myš a Tab)'), states()])) }),
};
export const DlouhyText: Story = {
    name: 'Dlouhý text a němčina',
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    button({ color: 'success', icon: 'circle-play' }, 'Spustit hru s velmi dlouhým popiskem, který se musí zalomit'),
                    inLanguage('de_DE', () => button({ color: 'primary', icon: 'floppy-disk' }, 'Spiel vorbereiten und speichern')),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Tlačítka',
                [
                    { src: printButtons, scale: 1 },
                    { src: clearAll, scale: 1 },
                ],
                () =>
                    stack(
                        [
                            row(
                                [
                                    button({ color: 'info', size: 'l', icon: 'print' }, '× 1'),
                                    button({ color: 'info', size: 'l', icon: 'print' }, '× 2'),
                                    button({ color: 'info', size: 'l', icon: 'print' }, '×'),
                                    button({ color: 'secondary', size: 'l', icon: 'display', label: 'Výsledková tabule' }),
                                ],
                                '0',
                            ),
                            button({ color: 'danger', size: 'l', icon: 'trash', label: 'Smazat vše' }),
                        ],
                        '0.5rem',
                    ),
            ),
    }),
};

export const StavyCitelne: Story = {
    name: 'Stavy, čitelnější',
    render: () => ({ setup: () => () => readableThemes(() => stack([all(), states()])) }),
};
const outlines = () => row(colors.map((color) => button({ color, outline: true }, color)));
export const Citelnejsi: Story = {
    name: 'Dnes | nově | čitelnější',
    render: () => ({ setup: () => () => compare('Obrysová tlačítka (dnes např. „Skrýt“ a stav vesty)', [], outlines, () => readable(outlines())) }),
};
