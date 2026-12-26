import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, compare, inLanguage, row, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-vest-status.png';
import '../AppPopover/AppPopover.css';
import type { Vest } from '../gameTypes';
import AppVestStatus from './AppVestStatus.vue';

/** The panel with the popover's frame, without the popover (that one is in AppVestList). */
const panel = (status: Vest['status'], info: string) =>
    h({
        setup() {
            const value = ref({ status, info });
            return () =>
                h('div', [
                    h('div', { class: 'app-popover', style: { inlineSize: 'fit-content' } }, [
                        h('p', { class: 'app-popover__title' }, 'Stav vesty'),
                        h('div', { class: 'app-popover__body' }, [
                            h(AppVestStatus, {
                                vest: 3,
                                ...value.value,
                                onChange: (_vest: number, next: { status: Vest['status']; info: string }) => (value.value = next),
                            }),
                        ]),
                    ]),
                    h('p', { role: 'status', style: { fontSize: 'var(--step--1)' } }, `${value.value.status}: ${value.value.info}`),
                ]);
        },
    });

const meta = { title: 'LAC/Hra/AppVestStatus' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('V pořádku, hratelná, nefunkční; dlouhá poznámka'),
                    row([panel('ok', ''), panel('playable', 'Testovací poznámka')], '1rem'),
                    panel('broken', 'Po hře nedrží v konektoru kabel a senzor na zádech nereaguje, zkontrolovat před víkendem.'),
                    inLanguage('de_DE', () => panel('playable', 'Testnotiz')),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () => compare('Stav vesty', [{ src: today, scale: 2 }], () => panel('playable', '')),
    }),
};
