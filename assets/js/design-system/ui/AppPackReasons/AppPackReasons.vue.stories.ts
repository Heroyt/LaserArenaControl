import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, inLanguage, row, themes } from '../../stories/lac';
import today from '../../stories/today/setup-pack-popover.png';
import '../AppPopover/AppPopover.css';
import type { PackSign } from '../gameTypes';
import AppPackReasons from './AppPackReasons.vue';

const sign = (battery: boolean, reasons: PackSign['reasons']): PackSign => ({ severity: 'bad', label: 'Vesta 6', battery, reasons });
const lost = sign(true, [{ text: 'Vesta 6 neposlala výsledky.', hint: 'Před další hrou ji nabijte.' }]);
const two = sign(true, [
    { text: 'Baterie 2 z 9 (po hře ve 13:01).', hint: 'Nabijte ji před hrou.' },
    { text: 'Vesta se během poslední hry dvakrát vypnula a zapnula, zřejmě kvůli uvolněnému kabelu baterie.', hint: 'Zkontrolujte kabel.' },
]);
const radio = sign(false, [{ text: 'Výpadky rádiového spojení.', hint: 'Zkontrolujte anténu.' }]);

const panel = (value: PackSign) =>
    h('div', { class: 'app-popover' }, [h('div', { class: 'app-popover__body' }, [h(AppPackReasons, { sign: value, overviewUrl: '#packs' })])]);

const meta = { title: 'LAC/Hra/AppPackReasons' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                row(
                    [
                        panel(lost),
                        panel(two),
                        panel(radio),
                        inLanguage('de_DE', () =>
                            panel(sign(true, [{ text: 'Die Weste 6 hat nichts gesendet.', hint: 'Vor dem nächsten Spiel laden.' }])),
                        ),
                    ],
                    '1rem',
                ),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Důvody u sady', [{ src: today, scale: 2 }], () => panel(lost)) }),
};
