import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, compare, inLanguage, stack, teams, themes } from '../../stories/lac';
import today from '../../stories/today/setup-bubble.png';
import AppPlayerRow from '../AppPlayerRow/AppPlayerRow.vue';
import AppBubble from './AppBubble.vue';

/** The bubble over a stand-in of the control it speaks about. */
const over = (props: Record<string, unknown>) =>
    h('div', { style: { position: 'relative', display: 'flex', inlineSize: '12rem', paddingBlockStart: '4rem' } }, [
        h('div', { style: { position: 'relative', flex: 1, blockSize: '2.5rem', background: 'var(--vest-cell)' } }, [h(AppBubble, props)]),
    ]);

const meta = { title: 'LAC/Základ/AppBubble' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Chyba, která brání nahrání'),
                    over({ message: 'Vyplňte alespoň dva hráče.' }),
                    caption('Upozornění, hra se přesto nahraje'),
                    over({ message: 'Hráč nemá tým, do hry se nenahraje.', tone: 'warning' }),
                    caption('Dlouhý text a němčina'),
                    over({ message: 'Vyberte alespoň dva týmy, jinak nelze hráče spravedlivě rozdělit do týmů.' }),
                    inLanguage('de_DE', () => over({ message: 'Der Spieler hat kein Team und wird nicht geladen.', tone: 'warning' })),
                ]),
            ),
    }),
};

export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Bublina u řádku', [{ src: today, scale: 2 }], () =>
                h('div', { style: { inlineSize: '40rem', paddingBlockStart: '4.75rem' } }, [
                    h(AppPlayerRow, {
                        teams,
                        vest: { num: 1, type: 'vest', status: 'ok', info: '' },
                        player: { name: '', team: null, skill: 1, vip: false, birthday: false, registered: false },
                        error: 'Vyplňte alespoň dva hráče.',
                    }),
                ]),
            ),
    }),
};
