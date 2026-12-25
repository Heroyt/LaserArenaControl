import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref, useTemplateRef } from 'vue';
import { darkPage, inLanguage } from '../../stories/lac';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppPopover from './AppPopover.vue';

/** A button that opens the panel beside itself. */
const demo = (props: Record<string, unknown>, button: string, text: string, startOpen = false) =>
    h({
        setup() {
            const open = ref(false);
            const anchor = useTemplateRef<HTMLElement>('anchor');
            return () =>
                h('div', { style: { padding: '1rem' } }, [
                    h('span', { ref: 'anchor', style: { display: 'inline-block' } }, [
                        h(AppColorButton, { onClick: () => (open.value = !open.value) }, () => button),
                    ]),
                    h(
                        AppPopover,
                        { ...props, open: open.value, anchor: anchor.value, 'onUpdate:open': (value: boolean) => (open.value = value) } as never,
                        () => [h('p', { style: { margin: 0 } }, text), h(AppColorButton, { size: 's', outline: true }, () => 'Akce')],
                    ),
                ]);
        },
        mounted() {
            if (startOpen) (this.$el as HTMLElement).querySelector('button')?.click();
        },
    });

const long = 'Sada ve vestě 6 naposledy neposlala výsledky. Před další hrou ji nabijte, nebo vyměňte baterii za nabitou.';
const meta = { title: 'LAC/Základ/AppPopover' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Zavreny: Story = {
    name: 'Zavřený',
    render: () => ({
        setup: () => () =>
            h('div', { style: { display: 'flex', gap: '2rem', flexWrap: 'wrap' } }, [
                demo({ label: 'Sada', side: 'right' }, 'Panel vedle', long),
                demo({ label: 'Stav vesty', title: 'Stav vesty', dim: true, side: 'right' }, 'Se ztmavením a záhlavím', long),
                inLanguage('de_DE', () =>
                    demo({ label: 'Akkupack' }, 'Akkupack', 'Die Weste 6 hat die Ergebnisse nicht gesendet. Laden Sie sie vor dem nächsten Spiel.'),
                ),
            ]),
    }),
};
export const Otevreny: Story = {
    name: 'Otevřený',
    render: () => ({ setup: () => () => demo({ label: 'Sada', side: 'right' }, 'Panel', long, true) }),
};
export const SeZtmavenim: Story = {
    name: 'Se ztmavením',
    render: () => ({
        setup: () => () => demo({ label: 'Stav vesty', title: 'Stav vesty', dim: true, side: 'right' }, 'Panel', long, true),
    }),
};
export const Tmavy: Story = {
    name: 'Tmavý',
    render: () => ({ setup: () => () => darkPage(() => demo({ label: 'Stav vesty', title: 'Stav vesty' }, 'Panel', long, true)) }),
};
