import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import todayMenu from '../../stories/today/setup-gate-menu.png';
import todayCopies from '../../stories/today/setup-print-menu.png';
import today from '../../stories/today/setup-print.png';
import AppPrintControls from './AppPrintControls.vue';

const one = (width = '19.5rem') =>
    h({
        setup() {
            const said = ref('');
            return () =>
                h('div', { style: { inlineSize: '100%', maxInlineSize: width } }, [
                    h(AppPrintControls, {
                        actions: ['Testovací obrazovka'],
                        onPrint: (copies: number) => (said.value = `tisk ${copies}×`),
                        onShowLastGame: () => (said.value = 'poslední hra na tabuli'),
                        onGateEvent: (name: string) => (said.value = `akce ${name}`),
                    }),
                    h('p', { role: 'status', style: { margin: 0, fontSize: 'var(--step--1)' } }, said.value),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppPrintControls' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([one(), one('14rem'), inLanguage('de_DE', () => one())])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Tisk a výsledková tabule (nabídky se otevřou kliknutím)',
                [
                    { src: today, scale: 2 },
                    { src: todayCopies, scale: 2 },
                    { src: todayMenu, scale: 2 },
                ],
                () => one(),
            ),
    }),
};
