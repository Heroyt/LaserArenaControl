import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { darkPage, row } from '../../stories/lac';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppBusy from './AppBusy.vue';

type State = 'idle' | 'loading' | 'success' | 'error';

/** The corner ring and the marks stand still where they are; the overlay opens from a button and ends by itself. */
const corner = (state: State) =>
    h('div', { style: { position: 'relative', inlineSize: '5rem', blockSize: '5rem', transform: 'translateZ(0)' } }, [
        h(AppBusy, { state, variant: 'corner' }),
    ]);

const overlay = () =>
    h({
        setup() {
            const state = ref<State>('idle');
            let result: State = 'success';
            const run = (end: State) => {
                result = end;
                state.value = 'loading';
                setTimeout(() => (state.value = result), 2000);
                setTimeout(() => (state.value = 'idle'), 3200);
            };
            return () =>
                h('div', [
                    row([
                        h(AppColorButton, { onClick: () => run('success') }, () => 'Nahrát (povede se)'),
                        h(AppColorButton, { color: 'danger', onClick: () => run('error') }, () => 'Nahrát (selže)'),
                    ]),
                    h(AppBusy, { state: state.value }),
                ]);
        },
    });

const meta = { title: 'LAC/Základ/AppBusy' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

const corners = () => row((['loading', 'success', 'error'] as const).map(corner), '2rem');

export const Stavy: Story = { render: () => ({ setup: () => () => h('div', [corners(), overlay()]) }) };
export const Tmavy: Story = { name: 'Tmavý', render: () => ({ setup: () => () => darkPage(() => h('div', [corners(), overlay()])) }) };
export const Nahravani: Story = { name: 'Nahrávání', render: () => ({ setup: () => () => h(AppBusy, { state: 'loading' }) }) };
export const Hotovo: Story = { render: () => ({ setup: () => () => h(AppBusy, { state: 'success' }) }) };
export const Chyba: Story = { render: () => ({ setup: () => () => h(AppBusy, { state: 'error' }) }) };
export const Prepnuti: Story = {
    name: 'Z překryvu do rohu',
    render: () => ({
        setup: () => {
            const variant = ref<'overlay' | 'corner'>('overlay');
            const state = ref<State>('idle');
            const start = () => {
                state.value = 'loading';
                setTimeout(() => (variant.value = 'corner'), 500);
            };
            return () => [h('button', { type: 'button', onClick: start }, 'Spustit'), h(AppBusy, { state: state.value, variant: variant.value })];
        },
    }),
};
export const NahravaniVRohu: Story = {
    name: 'Nahrávání v rohu',
    render: () => ({ setup: () => () => h(AppBusy, { state: 'loading', variant: 'corner' }) }),
};
