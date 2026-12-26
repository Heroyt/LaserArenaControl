import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, darkPage, inLanguage, row, stack } from '../../stories/lac';
import AppActionMenu from './AppActionMenu.vue';

const printer = () => [h('i', { class: 'fa-solid fa-print', 'aria-hidden': 'true' }), ' ×'];
const screen = () => h('i', { class: 'fa-solid fa-display', 'aria-hidden': 'true' });
const copies = [3, 4, 5].map((n) => ({ id: String(n), label: `× ${n}` }));

const demo = (props: Record<string, unknown>, icon: () => unknown) =>
    h({
        setup() {
            const chosen = ref('');
            return () =>
                h('div', [
                    h(AppActionMenu, { ...props, onSelect: (id: string) => (chosen.value = id) } as never, { default: icon }),
                    h('p', { role: 'status' }, chosen.value ? `Vybráno: ${chosen.value}` : 'Nic nevybráno'),
                ]);
        },
    });

const meta = { title: 'LAC/Základ/AppActionMenu' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

const content = () =>
    stack([
        caption('Kopie 3 až 5 a akce výsledkové tabule; dlouhé názvy a němčina'),
        row([
            demo({ label: 'Tisknout poslední hru ×', items: copies }, printer),
            demo(
                {
                    label: 'Akce výsledkové tabule',
                    color: 'secondary',
                    items: [
                        { id: 'last', label: 'Zobrazit poslední hru', icon: 'bullseye' },
                        { id: 'screen', label: 'Testovací obrazovka s velmi dlouhým názvem' },
                    ],
                },
                screen,
            ),
            demo({ label: 'Nedostupné', items: copies, disabled: true }, printer),
        ]),
        inLanguage('de_DE', () =>
            demo(
                { label: 'Ergebnisanzeige', color: 'secondary', items: [{ id: 'last', label: 'Letztes Spiel anzeigen', icon: 'bullseye' }] },
                screen,
            ),
        ),
    ]);

export const Stavy: Story = { render: () => ({ setup: () => content }) };
export const Tmavy: Story = { name: 'Tmavý', render: () => ({ setup: () => () => darkPage(content) }) };
export const Otevrene: Story = {
    name: 'Otevřené',
    render: () => ({
        setup: () => () => h('div', { style: { minBlockSize: '12rem' } }, [demo({ label: 'Tisknout poslední hru ×', items: copies }, printer)]),
    }),
    play: async ({ canvasElement }) => {
        canvasElement.querySelector('button')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    },
};
