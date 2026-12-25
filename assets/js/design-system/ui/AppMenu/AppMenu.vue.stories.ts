import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import AppDialog from '../AppDialog/AppDialog.vue';
import AppMenu from './AppMenu.vue';

const meta = {
    title: 'Components/AppMenu',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppMenu,
    args: {
        label: 'Actions',
        align: 'start',
        disabled: false,
        items: [
            { id: 'rename', label: 'Rename' },
            { id: 'duplicate', label: 'Duplicate' },
            { id: 'archive', label: 'Archive', disabled: true },
            { id: 'delete', label: 'Delete', variant: 'danger' },
        ],
    },
    argTypes: { align: { control: 'inline-radio', options: ['start', 'center', 'end'] } },
    render: (args) => ({ setup: () => () => h(AppMenu, args) }),
} satisfies Meta<typeof AppMenu>;

export default meta;
type Story = StoryObj<typeof meta>;

/** Closed: a button. Enter, Space or the Down arrow open it. */
export const Closed: Story = {};
export const Disabled: Story = { args: { disabled: true } };

/** In a modal dialog: the menu opens above the dialog and works, though the page behind the dialog is inert. */
export const InDialog: Story = {
    render: (args) => ({
        setup() {
            const chosen = ref('');
            return () =>
                h(AppDialog, { title: 'Draft actions', open: true }, () => [
                    h(AppMenu, { ...args, onSelect: (id: string) => (chosen.value = id) }),
                    h('p', { role: 'status' }, chosen.value ? `Chosen: ${chosen.value}` : 'Nothing chosen'),
                ]);
        },
    }),
};
