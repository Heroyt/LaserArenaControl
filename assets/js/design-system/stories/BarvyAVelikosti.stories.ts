import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, row, stack, teams, themes } from './lac';

/** Name of the token, what it is for, and the token of the text on it. */
const colors: [string, string, string?][] = [
    ['--surface', 'pozadí'],
    ['--surface-raised', 'zvýšené pozadí'],
    ['--text', 'text'],
    ['--text-muted', 'tlumený text'],
    ['--border', 'rámečky'],
    ['--accent', 'modrá (hlavní)', '--accent-contrast'],
    ['--success', 'zelená', '--lac-success-contrast'],
    ['--danger', 'červená', '--danger-contrast'],
    ['--lac-warning', 'žlutá', '--lac-warning-contrast'],
    ['--warning', 'oranžová (zkontrolovat)'],
    ['--lac-info', 'tyrkysová', '--lac-info-contrast'],
    ['--lac-secondary', 'šedá', '--lac-secondary-contrast'],
    ['--lac-purple', 'fialová', '--lac-purple-contrast'],
    ['--lac-purple-light', 'narozeniny'],
    ['--lac-gold', 'VIP'],
    ['--lac-gold-light', 'úroveň 5'],
    ['--lac-lime', 'úroveň 4'],
    ['--lac-muted', 'vypnuté přepínače'],
];
const sizes: [string, string][] = [
    ['--step--1', 'malý text'],
    ['--step-0', 'text'],
    ['--step-1', 'nadpis dialogu'],
    ['--step-2', 'čas v liště'],
    ['--step-3', 'nadpis'],
    ['--step-4', 'čas v panelu'],
    ['--step-5', 'velký nadpis'],
];
const boxes: [string, string][] = [
    ['--control-min-block-size', 'tlačítko a pole'],
    ['--control-large-block-size', 'ovládání hry'],
    ['--vest-row-block-size', 'řádek vesty'],
    ['--team-segment-inline-size', 'šířka týmu'],
];

const swatch = ([token, use, text]: [string, string, string?]) =>
    h(
        'div',
        {
            style: {
                inlineSize: '12rem',
                padding: '0.5rem',
                border: '1px solid var(--border)',
                borderRadius: 'var(--radius-control)',
                background: `var(${token})`,
                color: text ? `var(${text})` : 'inherit',
            },
        },
        [
            // Without its own text colour the label sits on a plate, so that it can be read on any colour.
            h('div', { style: text ? {} : { background: 'var(--surface)', color: 'var(--text)', padding: '0 0.25rem' } }, [
                h('strong', use),
                h('div', { style: { fontSize: 'var(--step--1)' } }, token),
            ]),
        ],
    );

const meta = { title: 'Barvy a velikosti' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Tokeny: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Barvy (assets/css/tokens.css)'),
                    row(colors.map(swatch)),
                    caption('Barvy týmů dává nastavení arény (tady výchozí LaserMaxx)'),
                    row(
                        teams.map((team) =>
                            h(
                                'div',
                                { style: { inlineSize: '8rem', padding: '0.5rem', background: team.color, color: team.textColor } },
                                team.defaultName,
                            ),
                        ),
                    ),
                    caption('Velikosti písma: Montserrat, nadpisy Oxanium (když je v počítači), tloušťka nadpisu 500'),
                    ...sizes.map(([token, use]) => h('div', { style: { fontSize: `var(${token})` } }, `${use} ${token}`)),
                    h('h2', { style: { margin: 0, fontFamily: 'var(--font-heading)', fontWeight: 'var(--weight-heading)' } }, 'Nadpis stránky'),
                    caption('Výšky a šířky ovládacích prvků'),
                    ...boxes.map(([token, use]) =>
                        row([
                            h('div', {
                                style: {
                                    blockSize: `var(${token})`,
                                    inlineSize: token.includes('inline') ? `var(${token})` : '8rem',
                                    background: 'var(--accent)',
                                },
                            }),
                            h('span', `${use} ${token}`),
                        ]),
                    ),
                    caption('Mezery --space-3xs až --space-3xl, zaoblení --radius-control a --radius-surface'),
                    row(
                        ['3xs', '2xs', 'xs', 's', 'm', 'l', 'xl', '2xl', '3xl'].map((step) =>
                            h('div', {
                                title: step,
                                style: { inlineSize: `var(--space-${step})`, blockSize: '2rem', background: 'var(--text-muted)' },
                            }),
                        ),
                    ),
                ]),
            ),
    }),
};
