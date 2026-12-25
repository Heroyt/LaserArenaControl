import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, inLanguage, readable, readableThemes, themes } from '../../stories/lac';
import packNotice from '../../stories/today/pack-notice.png';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppNotice from './AppNotice.vue';

const actions =
    (first = 'Stav vest', second = 'Skrýt') =>
    () =>
        [first, second].map((text) => h(AppColorButton, { color: 'secondary', outline: true, size: 's' }, () => text));
const notice = (tone: 'check' | 'bad', title: string, text?: string, buttons = actions()) =>
    h(AppNotice, { tone, title }, { ...(text ? { default: () => text } : {}), actions: buttons });
const bad = () => notice('bad', 'Vesta 6 neposlala výsledky.', 'Výsledky z této hry jsou ztracené. Před další hrou ji nabijte.');
const check = () => notice('check', 'Vesta 4 se během hry vypnula (1×).', 'Zkontrolujte kontakty baterie, kabel a napájecí sadu.');
const box = (content: unknown[]) => h('div', { style: { inlineSize: '100%', display: 'grid', gap: '0.75rem' } }, content as never);

const meta = { title: 'LAC/Základ/AppNotice' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                box([
                    bad(),
                    check(),
                    notice('check', 'Jen nadpis'),
                    notice(
                        'bad',
                        'Vesty 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11 a 12 neposlaly výsledky a mají velmi dlouhý nadpis, který se zalomí.',
                        'Dlouhá rada: nabijte baterie, zkontrolujte kabely a napájecí sady a teprve potom spusťte další hru.'.repeat(2),
                    ),
                    inLanguage('de_DE', () =>
                        notice(
                            'bad',
                            'Weste 6 hat keine Ergebnisse gesendet.',
                            'Die Ergebnisse dieses Spiels sind verloren. Laden Sie die Weste vor dem nächsten Spiel auf.',
                            actions('Zustand der Westen', 'Ausblenden'),
                        ),
                    ),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Upozornění na sady', [{ src: packNotice, scale: 1 }], () =>
                h('div', { style: { inlineSize: '81rem', maxInlineSize: '90vw' } }, [box([bad(), check()])]),
            ),
    }),
};

export const StavyCitelne: Story = {
    name: 'Stavy, čitelnější',
    render: () => ({ setup: () => () => readableThemes(() => box([bad(), check(), notice('check', 'Jen nadpis')])) }),
};
export const Citelnejsi: Story = {
    name: 'Dnes | nově | čitelnější',
    render: () => ({
        setup: () => () =>
            compare(
                'Upozornění na sady',
                [{ src: packNotice, scale: 1 }],
                () => box([bad(), check()]),
                () => readable(box([bad(), check()])),
            ),
    }),
};
