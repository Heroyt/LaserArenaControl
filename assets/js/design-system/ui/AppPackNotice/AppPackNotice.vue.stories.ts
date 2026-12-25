import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { logged } from '../../stories/drawersData';
import { caption, compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/pack-notice.png';
import AppPackNotice from './AppPackNotice.vue';

const items = [
    { severity: 'bad' as const, text: 'Vesta 6 neposlala výsledky.', hint: 'Výsledky z této hry jsou ztracené. Před další hrou ji nabijte.' },
    { severity: 'check' as const, text: 'Vesta 4 se během hry vypnula (1×).', hint: 'Zkontrolujte kontakty baterie, kabel a napájecí sadu.' },
];
const long = [
    {
        severity: 'bad' as const,
        text: 'Vesty 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11 a 12 neposlaly výsledky poslední hry a mají dlouhý nadpis.',
        hint: 'Nabijte baterie, zkontrolujte kabely a napájecí sady a teprve potom spusťte další hru. '.repeat(3),
    },
];
const notice = (list: typeof items | typeof long = items, log?: (entry: string) => void) =>
    h(AppPackNotice, { items: list, overviewUrl: '/settings/packs', onDismiss: () => log?.('dismiss') });

const meta = { title: 'LAC/Nová hra/AppPackNotice' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Ztracené výsledky a vypnutí'),
                    notice(),
                    caption('Dlouhé texty'),
                    notice(long),
                    caption('Bez upozornění: nic'),
                    notice([]),
                    caption('Německy'),
                    inLanguage('de_DE', () =>
                        notice([
                            { severity: 'bad', text: 'Weste 6 hat keine Ergebnisse gesendet.', hint: 'Die Ergebnisse dieses Spiels sind verloren.' },
                        ]),
                    ),
                ]),
            ),
    }),
};
export const Udalosti: Story = { name: 'Události', render: () => ({ setup: () => () => logged((log) => notice(items, log)) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Upozornění nad formulářem', [{ src: today, scale: 2 }], () =>
                h('div', { style: { inlineSize: '81rem', maxInlineSize: '90vw' } }, [notice()]),
            ),
    }),
};
