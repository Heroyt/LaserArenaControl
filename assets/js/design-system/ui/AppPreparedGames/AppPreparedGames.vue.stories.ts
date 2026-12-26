import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { logged, prepared, preparedLong } from '../../stories/drawersData';
import { caption, compare, inLanguage, panel, stack, teams, themes } from '../../stories/lac';
import today from '../../stories/today/drawer-prepared.png';
import AppPreparedGames from './AppPreparedGames.vue';

const list = (games = prepared, log?: (entry: string) => void) =>
    h(AppPreparedGames, {
        games,
        teams,
        onLoad: (id: number) => log?.(`load ${id}`),
        onDelete: (id: number) => log?.(`delete ${id}`),
        onDeleteAll: () => log?.('deleteAll'),
    });

const meta = { title: 'LAC/Nová hra/AppPreparedGames' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Připravené hry všech zdrojů'),
                    panel('25rem', list()),
                    caption('Žádná'),
                    panel('25rem', list([])),
                    caption('Dlouhé texty, 20 hráčů'),
                    panel('17rem', list(preparedLong)),
                    caption('Německy'),
                    inLanguage('de_DE', () => panel('25rem', list(prepared.slice(0, 2)))),
                ]),
            ),
    }),
};
export const Udalosti: Story = {
    name: 'Události',
    render: () => ({
        setup: () => {
            const games = ref(prepared);
            return () =>
                logged((log) =>
                    panel(
                        '25rem',
                        list(games.value, (entry) => {
                            log(entry);
                            if (entry.startsWith('delete ')) games.value = games.value.filter((game) => `delete ${game.id}` !== entry);
                            if (entry === 'deleteAll') games.value = [];
                        }),
                    ),
                );
        },
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () => compare('Připravené hry', [{ src: today, scale: 1 }], () => h('div', { style: { inlineSize: '25rem' } }, [list()])),
    }),
};
