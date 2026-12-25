import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppButton from '../AppButton/AppButton.vue';
import AppDialog from './AppDialog.vue';

const meta = {
    title: 'Components/AppDialog',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppDialog,
    args: { title: 'Delete the draft?', closeLabel: 'Close', closedby: 'any' },
    argTypes: { closedby: { control: 'inline-radio', options: ['any', 'closerequest', 'none'] } },
} satisfies Meta<typeof AppDialog>;

export default meta;
type Story = StoryObj<typeof meta>;

const body = () => h('p', 'The draft and its attachments are removed for everyone. This cannot be undone.');
const footer = () => [
    h(AppButton, { variant: 'ghost', commandfor: 'story-dialog', command: 'close' }, () => 'Keep it'),
    h(AppButton, { variant: 'danger', commandfor: 'story-dialog', command: 'close' }, () => 'Delete'),
];

/** Closed: the opener is a native invoker command (`command="show-modal"`), no script. */
export const Closed: Story = {
    render: (args) => ({
        setup: () => () =>
            h('div', [
                h(AppButton, { commandfor: 'story-dialog', command: 'show-modal' }, () => 'Delete the draft'),
                h(AppDialog, { ...args, id: 'story-dialog' }, { default: body, footer }),
            ]),
    }),
};

/** The focus starts on the safe action: `autofocus` on a control of the dialog, here "Keep it" of a destructive confirmation. Without it the focus starts on the close button. */
export const InitialFocus: Story = {
    render: (args) => ({
        setup: () => () =>
            h('div', [
                h(AppButton, { commandfor: 'story-dialog', command: 'show-modal' }, () => 'Delete the draft'),
                h(
                    AppDialog,
                    { ...args, id: 'story-dialog' },
                    {
                        default: body,
                        footer: () => [
                            h(AppButton, { variant: 'ghost', commandfor: 'story-dialog', command: 'close', autofocus: true }, () => 'Keep it'),
                            h(AppButton, { variant: 'danger', commandfor: 'story-dialog', command: 'close' }, () => 'Delete'),
                        ],
                    },
                ),
            ]),
    }),
};

/** Open: bound with `v-model:open`. */
export const Open: Story = {
    render: (args) => ({
        setup: () => () => h(AppDialog, { ...args, id: 'story-dialog', open: true }, { default: body, footer }),
    }),
};

/** A light dismiss asks first: a `cancel` listener that calls `preventDefault()` keeps the dialog open. */
export const CancelKeepsOpen: Story = {
    render: (args) => ({
        setup: () => () =>
            h('div', [
                h(AppButton, { commandfor: 'story-dialog', command: 'show-modal' }, () => 'Delete the draft'),
                h(AppDialog, { ...args, id: 'story-dialog', onCancel: (event: Event) => event.preventDefault() }, { default: body, footer }),
            ]),
    }),
};

export const WithoutFooter: Story = {
    render: (args) => ({
        setup: () => () => h(AppDialog, { ...args, id: 'story-dialog', open: true }, { default: body }),
    }),
};

export const OpenerAndCluster: Story = {
    render: (args) => ({
        setup: () => () =>
            h('div', [
                h('div', { class: 'app-cluster' }, [
                    h(AppButton, { commandfor: 'story-dialog', command: 'show-modal' }, () => 'Open'),
                    h(AppButton, { variant: 'secondary' }, () => 'Another control'),
                ]),
                h(AppDialog, { ...args, id: 'story-dialog' }, { default: body, footer }),
            ]),
    }),
};
