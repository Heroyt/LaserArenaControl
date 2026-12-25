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
            compare('Číslo vesty', [{ src: vestNumbers, scale: 2 }], () =>
                stack(
                    [
                        cell({ vest: vest(1), team: teams[0] }),
                        cell({ vest: vest(2), team: teams[1] }),
                        cell({ vest: vest(3, { status: 'playable' }), team: teams[2], pack: sign('check') }),
                        cell({ vest: vest(4), team: teams[3] }),
                        cell({ vest: vest(5), team: teams[4] }),
                        cell({ vest: vest(6), team: teams[5], pack: sign('check') }),
                        cell({ vest: vest(18, { type: 'gun', status: 'broken' }) }),
                    ],
                    '0.5rem',
                ),
            ),
    }),
};

/** Every sign on every team colour; a gun with two digits is the tightest case. */
const signs: [Partial<Vest>, PackSign | undefined][] = [
    [{}, undefined],
    [{ status: 'playable' }, undefined],
    [{ status: 'broken' }, undefined],
    [{}, sign('check')],
    [{}, sign('bad')],
    [{ status: 'playable' }, sign('check')],
    [{ status: 'broken' }, sign('bad')],
];
export const VsechnyZnaky: Story = {
    name: 'Všechny znaky a barvy',
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack(
                    signs.flatMap(([extra, pack]) =>
                        (['vest', 'gun'] as const).map((type) =>
                            row(
                                [undefined, ...teams].map((team) => cell({ vest: vest(type === 'gun' ? 18 : 6, { ...extra, type }), team, pack })),
                                '0.5rem',
                            ),
                        ),
                    ),
                    '0.375rem',
                ),
            ),
    }),
};
