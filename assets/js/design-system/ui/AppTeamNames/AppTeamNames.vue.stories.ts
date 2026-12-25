import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, teams, themes } from '../../stories/lac';
import today from '../../stories/today/setup-teams.png';
import AppTeamNames from './AppTeamNames.vue';

type Team = { key: number; color: string; textColor: string; count: number; name: string; error?: 'empty' | 'long' };
const of = (keys: number[], names: Record<number, string> = {}): Team[] =>
    keys.map((key) => ({ ...teams[key]!, count: 2, name: names[key] ?? teams[key]!.defaultName }));

const one = (start: Team[]) =>
    h({
        setup() {
            const list = ref(start);
            const rename = (key: number, name: string) =>
                (list.value = list.value.map((team) =>
                    team.key === key ? { ...team, name, error: name ? (name.length > 99 ? 'long' : undefined) : 'empty' } : team,
                ));
            return () =>
                h('div', { style: { inlineSize: '16rem', maxInlineSize: '100%' } }, [h(AppTeamNames, { teams: list.value, onSetTeamName: rename })]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppTeamNames' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    one([]),
                    one(of([0, 1, 2, 3, 4, 5])),
                    h('div', { style: { paddingBlockStart: '1rem' } }, [
                        one([{ ...of([1])[0]!, name: '', error: 'empty' as const }, ...of([2], { 2: 'Velmi dlouhý název týmu z narozenin' })]),
                    ]),
                    inLanguage('de_DE', () => one(of([0]))),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Týmy', [{ src: today, scale: 2 }], () => one(of([0, 1, 2]))) }),
};
