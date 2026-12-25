import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, teams, themes } from '../../stories/lac';
import todaySelected from '../../stories/today/setup-random-selected.png';
import today from '../../stories/today/setup-random-teams.png';
import type { TeamKey } from '../gameTypes';
import AppRandomTeams from './AppRandomTeams.vue';

const one = (start: TeamKey[] = [], props: Record<string, unknown> = {}) =>
    h({
        setup() {
            const selected = ref<TeamKey[]>(start);
            const said = ref('');
            return () =>
                h('div', { style: { inlineSize: '100%' } }, [
                    h(AppRandomTeams, {
                        teams,
                        ...props,
                        selected: selected.value,
                        'onUpdate:selected': (v: TeamKey[]) => (selected.value = v),
                        onShuffle: () => (said.value = `náhodně: ${selected.value.join(',')}`),
                        onShuffleFair: () => (said.value = 'náhodně fér'),
                    }),
                    h('p', { role: 'status', style: { margin: 0, textAlign: 'center' } }, said.value),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppRandomTeams' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    one(),
                    one([0, 2]),
                    h('div', { style: { paddingBlockStart: '1rem', inlineSize: '100%' } }, [one([0], { problem: true })]),
                    one([0, 1], { allowed: [0, 1] }),
                    inLanguage('de_DE', () => one([3])),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Náhodné týmy',
                [
                    { src: today, scale: 2 },
                    { src: todaySelected, scale: 2 },
                ],
                () => h('div', { style: { inlineSize: '40rem' } }, [one(), one([0, 2])]),
            ),
    }),
};
