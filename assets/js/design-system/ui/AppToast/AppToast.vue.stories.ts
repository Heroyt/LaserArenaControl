import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import toast from '../../stories/today/toast.png';
import AppToast from './AppToast.vue';

const offline = {
    tone: 'error' as const,
    title: 'Nepodařilo se připojit k aplikaci LaserMaxxControl. Zkontrolujte, že je spuštěná a dostupná.',
    message: 'PC agent LaserMaxx tohoto systému je offline.',
};
const one = (props: { message: string; title?: string; tone?: 'info' | 'success' | 'warning' | 'error' }) => h(AppToast, props);

const meta = { title: 'LAC/Základ/AppToast' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    one(offline),
                    one({ tone: 'success', title: 'Uloženo', message: 'Hra je připravená.' }),
                    one({ tone: 'warning', title: 'Pozor', message: 'Vesta 4 má slabou baterii.' }),
                    one({ tone: 'info', title: 'Restart', message: 'Restart může chvíli trvat.' }),
                    one({ tone: 'error', message: 'Bez nadpisu: velmi dlouhá zpráva ze serveru, která se musí zalomit. '.repeat(3) }),
                    inLanguage('de_DE', () => one({ tone: 'error', message: 'Der LaserMaxx-PC-Agent dieses Systems ist offline.' })),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Toast', [{ src: toast, scale: 1.25 }], () => one(offline)) }),
};
