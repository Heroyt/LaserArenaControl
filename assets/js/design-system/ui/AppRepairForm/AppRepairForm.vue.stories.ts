import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage, stack, themes } from '../../stories/lac';
import dialog from '../../stories/today/repair-dialog.png';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import '../AppDialog/AppDialog.css';
import '../AppModal/AppModal.css';
import AppRepairDialog from '../AppRepairDialog/AppRepairDialog.vue';
import AppRepairForm from './AppRepairForm.vue';

/** The dialog's own box, in the page instead of over it. */
const box = (title: string, busy = false) =>
    h('dialog', { class: 'app-dialog app-modal', open: true, 'data-plain': 'true', 'aria-label': title, style: { position: 'static', margin: 0 } }, [
        h('div', { class: 'app-dialog__header' }, [h('h2', { class: 'app-dialog__title' }, title)]),
        h('div', { class: 'app-dialog__body' }, [h(AppRepairForm, { today: '2026-12-25', busy })]),
    ]);
const opener = {
    setup() {
        const open = ref(false);
        return () =>
            h('div', [
                h(AppColorButton, { outline: true, icon: 'wrench', onClick: () => (open.value = true) }, () => 'Opraveno'),
                h(AppRepairDialog, {
                    name: 'Vesta 2',
                    today: '2026-12-25',
                    open: open.value,
                    'onUpdate:open': (value: boolean) => (open.value = value),
                    onSave: () => (open.value = false),
                }),
            ]);
    },
};

const meta = { title: 'LAC/Vesty/AppRepairDialog' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Otevreni: Story = { name: 'Otevření', render: () => opener };
export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    box('Vesta 2: co se opravilo?'),
                    box('Vesta 18: co se opravilo?', true),
                    inLanguage('de_DE', () => box('Weste 2: Was wurde repariert?')),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Zapsání opravy', [{ src: dialog, scale: 2 }], () => box('Vesta 2: co se opravilo?')) }),
};
