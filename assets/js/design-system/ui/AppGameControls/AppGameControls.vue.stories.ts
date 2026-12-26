import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, compare, inLanguage, stack, themes } from '../../stories/lac';
import armed from '../../stories/today/controls-armed.png';
import playing from '../../stories/today/controls-playing.png';
import standby from '../../stories/today/controls-standby.png';
import type { ConsoleStatus } from '../gameTypes';
import AppGameControls from './AppGameControls.vue';

const controls = (props: Record<string, unknown>) =>
    h('div', { style: { inlineSize: '40rem', maxInlineSize: '100%' } }, [h(AppGameControls, { status: 'STANDBY', ...props })]);

const meta = { title: 'LAC/Hra/AppGameControls' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Čeká (standby)'),
                    controls({ status: 'STANDBY' }),
                    caption('Nahraná hra'),
                    controls({ status: 'ARMED' }),
                    caption('Hraje se'),
                    controls({ status: 'PLAYING' }),
                    caption('Konzole ještě neodpověděla, neznámý stav'),
                    controls({ status: null }),
                    controls({ status: 'UNKNOWN' }),
                    caption('Stahování výsledků'),
                    controls({ status: 'DOWNLOADING' }),
                    caption('Příkaz se odesílá'),
                    controls({ status: 'STANDBY', busy: 'load' }),
                    caption('Bez ovládání konzole (jen nahrání a příprava), bez připravených her'),
                    controls({ controlEnabled: false }),
                    controls({ preparedEnabled: false }),
                    caption('Němčina'),
                    inLanguage('de_DE', () => controls({ status: 'ARMED' })),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Ovládání hry: čeká, nahraná, hraje se',
                [
                    { src: standby, scale: 2 },
                    { src: armed, scale: 2 },
                    { src: playing, scale: 2 },
                ],
                () =>
                    stack(
                        (['STANDBY', 'ARMED', 'PLAYING'] as const).map((status) => controls({ status })),
                        '0.5rem',
                    ),
            ),
    }),
};

/** A command that takes a moment and changes the console's status, as on the page. */
const command = {
    setup() {
        const status = ref<ConsoleStatus>('STANDBY');
        const busy = ref<'start'>();
        const start = () => {
            busy.value = 'start';
            setTimeout(() => {
                status.value = 'PLAYING';
                busy.value = undefined;
            }, 1000);
        };
        return () =>
            h('div', { style: { inlineSize: '40rem', maxInlineSize: '100%' } }, [
                h(AppGameControls, { status: status.value, busy: busy.value, onStart: start }),
            ]);
    },
};
export const Prikaz: Story = { name: 'Odeslání příkazu', render: () => command };
