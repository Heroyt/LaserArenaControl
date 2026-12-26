import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref, shallowRef } from 'vue';
import type { LiveSnapshot } from '../../../includes/liveFeed';
import { liveView, snapshot } from '../../stories/drawersData';
import { caption, compare, darkPage, inLanguage, stack, storyFrame, teams } from '../../stories/lac';
import today from '../../stories/today/live-panel.png';
import AppLivePanel from './AppLivePanel.vue';

type State = 'online' | 'offline' | 'none' | 'failed';
const panel = (state: State, snap: () => LiveSnapshot | null, folded = false) =>
    h(
        defineComponent({
            setup() {
                const chosen = ref(folded);
                const current = shallowRef(snap());
                return () =>
                    // Fixed over the window as on the page; a transformed box keeps each sample in its own place.
                    h('div', { style: { position: 'relative', transform: 'translateZ(0)', inlineSize: '25rem', blockSize: '54rem' } }, [
                        h(AppLivePanel, {
                            agentState: state,
                            agentName: state === 'none' ? '' : 'lac-simulator dev (simulated games, no arena)',
                            snapshot: current.value,
                            teams,
                            folded: chosen.value,
                            'onUpdate:folded': (value: boolean) => (chosen.value = value),
                        }),
                    ]);
            },
        }),
    );

const long = () =>
    snapshot(
        liveView({
            players: Array.from({ length: 20 }, (_, i) => ({
                ...liveView().players[0]!,
                vest: i + 1,
                name: i === 0 ? 'Maximiliána Dlouhá-Nejdelší' : `Hráč ${i + 1}`,
                team: i % 3,
                position: i + 1,
                score: 12345 - i,
            })),
            teams: [0, 1, 2].map((team) => ({ team, name: team ? 'Tým' : 'Velmi dlouhý název červeného týmu', players: 7, hits: 120, score: null })),
            incompleteSince: '14:25',
            unscored: 'mode',
            interrupted: true,
        }),
        { lostEvents: 12, dropped: 3 },
    );

const phases: [string, State, () => LiveSnapshot | null, boolean?][] = [
    ['Sbalený, jak začíná (i během hry)', 'online', () => snapshot(), true],
    ['Konzole volná', 'online', () => snapshot(liveView({ phase: 'idle', shown: false, players: [], teams: [] }))],
    ['Příprava hry', 'online', () => snapshot(liveView({ phase: 'setup', shown: false, players: [], teams: [] }))],
    ['Vstup do arény', 'online', () => snapshot(liveView({ phase: 'entry', startsInSeconds: 25 }))],
    ['Hra běží', 'online', () => snapshot()],
    ['Skončila', 'online', () => snapshot(liveView({ phase: 'over' }))],
    ['Výsledky, skrytý konec', 'online', () => snapshot(liveView({ phase: 'results', hidden: true, players: [] }))],
    ['Agent odpojený', 'offline', () => snapshot(liveView({ interrupted: true }))],
    ['Data nedostupná, bez snímku', 'failed', () => null],
    ['Varování a dlouhé texty', 'online', long],
];

const meta = { title: 'LAC/Nová hra/AppLivePanel' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '1rem', alignItems: 'start' } }, [
                ...phases.map(([name, state, snap, folded]) => stack([caption(name), panel(state, snap, folded)])),
                stack([caption('Německy'), inLanguage('de_DE', () => panel('online', () => snapshot()))]),
                stack([caption('Bez agenta a bez dat: nic'), panel('none', () => null)]),
            ]),
    }),
};
export const Hra: Story = {
    name: 'Během hry',
    render: () => ({
        setup: () => () =>
            h(AppLivePanel, {
                agentState: 'online',
                agentName: 'lac-simulator dev (simulated games, no arena)',
                snapshot: snapshot(),
                teams,
                folded: false,
            }),
    }),
};
export const HraSbalena: Story = {
    name: 'Během hry, jak začíná',
    render: () => ({
        setup: () => () =>
            h(AppLivePanel, { agentState: 'online', agentName: 'lac-simulator dev (simulated games, no arena)', snapshot: snapshot(), teams }),
    }),
};
export const HraDlouha: Story = {
    name: 'Varování a dlouhé texty přes okno',
    render: () => ({
        setup: () => () =>
            h(AppLivePanel, {
                agentState: 'offline',
                agentName: 'agent s velmi dlouhým názvem arény a konzole číslo jedna',
                snapshot: long(),
                teams,
                folded: false,
            }),
    }),
};
export const Tmavy: Story = {
    name: 'Tmavý',
    render: () => ({ setup: () => () => darkPage(() => stack([panel('online', () => snapshot()), panel('offline', long)])) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Živý panel během hry', [{ src: today, scale: 1 }], () => storyFrame('lac-nová-hra-applivepanel--hra', 368, 556, 'Nový panel')),
    }),
};
