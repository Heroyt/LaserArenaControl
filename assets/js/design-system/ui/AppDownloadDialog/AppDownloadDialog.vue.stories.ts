import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref } from 'vue';
import { opener } from '../../stories/drawersData';
import { compare, darkPage, inLanguage, row, stack, storyFrame } from '../../stories/lac';
import locked from '../../stories/today/download-locked.png';
import unlocked from '../../stories/today/download-unlocked.png';
import AppDownloadDialog from './AppDownloadDialog.vue';

/** The question as the page holds it: a command keeps the button spinning; the console's answer closes it. */
const question = (options: { lockSeconds?: number; busy?: 'retry' | 'cancel'; initially?: boolean; label?: string } = {}) =>
    h(
        defineComponent({
            setup() {
                const log = ref<string[]>([]);
                return () =>
                    stack([
                        opener(
                            options.label ?? 'Stahování čeká',
                            (open, set) =>
                                h(AppDownloadDialog, {
                                    open,
                                    busy: options.busy ?? null,
                                    lockSeconds: options.lockSeconds ?? 15,
                                    onRetry: () => {
                                        log.value.push('retry');
                                        set(false);
                                    },
                                    onCancel: () => {
                                        log.value.push('cancel');
                                        set(false);
                                    },
                                }),
                            options.initially,
                        ),
                        h('output', { 'data-log': '' }, log.value.join(' · ')),
                    ]);
            },
        }),
    );

const meta = { title: 'LAC/Nová hra/AppDownloadDialog' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            row([
                question({ label: 'Zamčené (15 s)' }),
                question({ label: 'Odemčené', lockSeconds: 0 }),
                question({ label: 'Opakování se posílá', lockSeconds: 0, busy: 'retry' }),
                inLanguage('de_DE', () => question({ label: 'Deutsch' })),
            ]),
    }),
};
export const Zamcene: Story = { name: 'Zamčené', render: () => ({ setup: () => () => question({ initially: true }) }) };
export const Odemcene: Story = { name: 'Odemčené', render: () => ({ setup: () => () => question({ initially: true, lockSeconds: 0 }) }) };
export const Tmave: Story = { name: 'Tmavé', render: () => ({ setup: () => () => darkPage(() => question({ initially: true })) }) };
export const Nemecke: Story = { name: 'Německy', render: () => ({ setup: () => () => inLanguage('de_DE', () => question({ initially: true })) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            stack([
                compare('Zamčené', [{ src: locked, scale: 1 }], () =>
                    storyFrame('lac-nová-hra-appdownloaddialog--zamcene', 540, 420, 'Nové zamčené'),
                ),
                compare('Odemčené', [{ src: unlocked, scale: 1 }], () =>
                    storyFrame('lac-nová-hra-appdownloaddialog--odemcene', 540, 420, 'Nové odemčené'),
                ),
            ]),
    }),
};
