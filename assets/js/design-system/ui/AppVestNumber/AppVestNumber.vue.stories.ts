import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, compare, row, stack, teams, themes } from '../../stories/lac';
import vestNumbers from '../../stories/today/vest-numbers.png';
import type { PackSign, Vest } from '../gameTypes';
import AppVestNumber from './AppVestNumber.vue';

const vest = (num: number, extra: Partial<Vest> = {}) => ({ num, type: 'vest' as const, status: 'ok' as const, info: '', ...extra });
const sign = (severity: 'check' | 'bad', battery = true): PackSign => ({
    severity,
    battery,
    label: severity === 'bad' ? 'Neposlala výsledky' : 'Zkontrolovat sadu',
    reasons: [],
});
const cell = (props: { vest: ReturnType<typeof vest> | Vest; team?: (typeof teams)[number]; pack?: PackSign }) => h(AppVestNumber, props);

const meta = { title: 'LAC/Hra/AppVestNumber' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Vesta a zbraň bez týmu, barvy týmů'),
                    row([
                        cell({ vest: vest(7) }),
                        cell({ vest: vest(18, { type: 'gun' }) }),
                        ...teams.map((team) => cell({ vest: vest(team.key + 1), team })),
                    ]),
                    caption('Značka obsluhy: hratelná, nefunkční'),
                    row([
                        cell({ vest: vest(3, { status: 'playable', info: 'Testovací poznámka' }) }),
                        cell({ vest: vest(18, { type: 'gun', status: 'broken' }) }),
                        cell({ vest: vest(3, { status: 'playable' }), team: teams[2] }),
                    ]),
                    caption('Sada: zkontrolovat (baterie), vadná, na barvě týmu, se značkou'),
                    row([
                        cell({ vest: vest(5), pack: sign('check') }),
                        cell({ vest: vest(6), pack: sign('bad') }),
                        cell({ vest: vest(4), pack: sign('check', false) }),
                        cell({ vest: vest(1), team: teams[0], pack: sign('bad') }),
                        cell({ vest: vest(88, { status: 'broken' }), pack: sign('bad') }),
                    ]),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Číslo vesty', [{ src: vestNumbers, scale: 1.25 }], () =>
                stack(
                    [
                        cell({ vest: vest(1), team: teams[0], pack: sign('check') }),
                        cell({ vest: vest(2), team: teams[1] }),
                        cell({ vest: vest(3, { status: 'playable' }) }),
                        cell({ vest: vest(4) }),
                        cell({ vest: vest(5), pack: sign('check') }),
                        cell({ vest: vest(6), pack: sign('check') }),
                    ],
                    '0.5rem',
                ),
            ),
    }),
};
