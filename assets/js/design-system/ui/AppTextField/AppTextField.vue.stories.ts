import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import AppCard from '../AppCard/AppCard.vue';
import AppTextField from './AppTextField.vue';

const meta = {
    title: 'Components/AppTextField',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppTextField,
    args: {
        label: 'Email address',
        type: 'email',
        name: 'email',
        autocomplete: 'email',
        required: false,
        disabled: false,
    },
    argTypes: { type: { control: 'select', options: ['text', 'email', 'password', 'search', 'tel', 'url'] } },
    // The v-model lives in the story so that typing works in the catalogue.
    render: (args) => ({
        setup() {
            const value = ref('');
            return () =>
                h(AppTextField, {
                    ...args,
                    modelValue: value.value,
                    'onUpdate:modelValue': (next: string) => (value.value = next),
                });
        },
    }),
} satisfies Meta<typeof AppTextField>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {};
export const WithHint: Story = { args: { hint: 'We only use it to send the receipt.' } };
// The hint and the placeholder are muted text; in a raised card (a sign-in form) their background is --surface-raised, the lighter of the two dark surfaces.
export const WithHintOnRaisedSurface: Story = {
    args: { hint: 'We only use it to send the receipt.' },
    render: (args) => ({
        setup() {
            const value = ref('');
            return () =>
                h(AppCard, { variant: 'raised' }, () =>
                    h(AppTextField, {
                        ...args,
                        placeholder: 'name@example.com',
                        modelValue: value.value,
                        'onUpdate:modelValue': (next: string) => (value.value = next),
                    }),
                );
        },
    }),
};
export const Required: Story = { args: { required: true } };
export const Invalid: Story = {
    args: { hint: 'We only use it to send the receipt.', error: 'Enter an email address like name@example.com.' },
};
export const Disabled: Story = { args: { disabled: true, hint: 'Set by your administrator.' } };
/** The caller's own description and invalid state are kept, joined with the hint and the error. */
export const CallerDescribedBy: Story = {
    render: (args) => ({
        setup() {
            const value = ref('');
            return () =>
                h('div', [
                    h('p', { id: 'story-note' }, 'The address is shared with the courier.'),
                    h(AppTextField, {
                        ...args,
                        'aria-describedby': 'story-note',
                        modelValue: value.value,
                        'onUpdate:modelValue': (next: string) => (value.value = next),
                    }),
                ]);
        },
    }),
};
export const CallerDescribedByWithHintAndError: Story = {
    ...CallerDescribedBy,
    args: { hint: 'We only use it to send the receipt.', error: 'Enter an email address.' },
};
/** The model as the parent sees it, for the composition of an IME. */
export const ModelEcho: Story = {
    args: { label: 'Name', type: 'text', name: 'name', autocomplete: undefined },
    render: (args) => ({
        setup() {
            const value = ref('');
            return () =>
                h('div', [
                    h(AppTextField, { ...args, modelValue: value.value, 'onUpdate:modelValue': (next: string) => (value.value = next) }),
                    h('output', { 'data-testid': 'model' }, value.value),
                ]);
        },
    }),
};
/** `type="number"`: the model is the input's text, like every other type. */
export const NumberType: Story = {
    args: { label: 'Quantity', type: 'number', name: 'quantity', autocomplete: undefined },
    render: (args) => ({
        setup() {
            const value = ref('');
            return () =>
                h('div', [
                    h(AppTextField, { ...args, modelValue: value.value, 'onUpdate:modelValue': (next: string) => (value.value = next) }),
                    h('output', { 'data-testid': 'model-type' }, typeof value.value),
                ]);
        },
    }),
};
export const Password: Story = {
    args: { label: 'Password', type: 'password', name: 'password', autocomplete: 'current-password', required: true },
};
