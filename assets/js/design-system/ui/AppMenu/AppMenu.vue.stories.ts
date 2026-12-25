import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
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
