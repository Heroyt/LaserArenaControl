import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, compare, stack, teams, themes } from '../../stories/lac';
import ocean from '../../stories/today/team-picker-ocean.png';
import red from '../../stories/today/team-picker-red.png';
import type { TeamKey } from '../gameTypes';
import AppTeamPicker from './AppTeamPicker.vue';

const picker = (initial: TeamKey | null, props: Record<string, unknown> = {}) =>
    h({
        setup() {
            const team = ref(initial);
            return () =>
                h(AppTeamPicker, { teams, ...props, modelValue: team.value, 'onUpdate:modelValue': (value: TeamKey | null) => (team.value = value) });
        },
    });

const meta = { title: 'LAC/Hra/AppTeamPicker' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Nevybráno'),
                    picker(null),
                    caption('Vybráno (klik na vybraný zruší)'),
                    picker(0),
                    picker(4),
                    caption('Jen dva týmy módu'),
                    picker(1, { allowed: [0, 1] }),
                    caption('Sbalený v úzkém řádku (otevře se najetím nebo fokusem)'),
                    picker(2, { collapsed: true }),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Výběr týmu',
                [
                    { src: red, scale: 1.25 },
                    { src: ocean, scale: 1.25 },
                ],
                () => stack([picker(0), picker(5)], '0.5rem'),
            ),
    }),
};
