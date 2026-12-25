import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, compare, inLanguage, stack, themes } from '../../stories/lac';
import armed from '../../stories/today/controls-armed.png';
import downloading from '../../stories/today/controls-downloading.png';
import playing from '../../stories/today/controls-playing.png';
import standby from '../../stories/today/controls-standby.png';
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
                    caption('Stahování výsledků'),
                    controls({ status: 'DOWNLOADING' }),
                    caption('Příkaz se odesílá'),
                    controls({ status: 'STANDBY', busy: 'load' }),
                    caption('Bez ovládání konzole (jen příprava), bez připravených her'),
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
                'Ovládání hry',
                [
                    { src: standby, scale: 1.25 },
                    { src: armed, scale: 1 },
                    { src: playing, scale: 1 },
                    { src: downloading, scale: 1 },
                ],
                () =>
                    stack(
                        (['STANDBY', 'ARMED', 'PLAYING', 'DOWNLOADING'] as const).map((status) => controls({ status })),
                        '0.5rem',
                    ),
            ),
    }),
};
