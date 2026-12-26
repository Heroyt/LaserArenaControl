import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-last-games.png';
import type { LastGame } from '../gameTypes';
import AppLastGames from './AppLastGames.vue';

export const games: LastGame[] = [
    {
        code: 'g1',
        fileNumber: 214,
        start: '2026-12-25T13:05:00',
        modeName: 'Team deathmatch',
        teamMode: true,
        playerCount: 8,
        teamCount: 2,
        playerNames: ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel'],
    },
    {
        code: 'g2',
        fileNumber: 213,
        start: '2026-12-25T12:40:00',
        modeName: 'Deathmatch',
        teamMode: false,
        playerCount: 1,
        teamCount: 0,
        playerNames: ['India'],
    },
];

const one = (list: LastGame[]) =>
    h({
        setup() {
            const code = ref('');
            return () =>
                h('div', { style: { inlineSize: '19.5rem', maxInlineSize: '100%' } }, [
                    h(AppLastGames, { games: list, modelValue: code.value, onSelect: (value: string) => (code.value = value) }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppLastGames', excludeStories: ['games'] } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => themes(() => stack([one(games), one([]), inLanguage('de_DE', () => one(games))])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Poslední hry', [{ src: today, scale: 2 }], () => one(games)) }),
};
export const Sklonovani: Story = {
    name: 'Skloňování počtů',
    render: () => ({ setup: () => () => one([{ ...games[0]!, playerCount: 4, teamCount: 3 }]) }),
};
