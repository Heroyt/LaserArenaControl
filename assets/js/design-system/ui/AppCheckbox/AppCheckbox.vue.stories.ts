import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import AppCard from '../AppCard/AppCard.vue';
import AppCheckbox from './AppCheckbox.vue';

const meta = {
    title: 'Components/AppCheckbox',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppCheckbox,
    args: { label: 'Send me the receipt by email', name: 'receipt', required: false, disabled: false },
    // The v-model lives in the story so that toggling works in the catalogue; `modelValue` in the args is the initial state.
    render: (args, { args: current }) => ({
        setup() {
            const checked = ref(Boolean((current as Record<string, unknown>).modelValue));
            return () =>
                h(AppCheckbox, {
                    ...args,
                    modelValue: checked.value,
                    'onUpdate:modelValue': (next: boolean) => (checked.value = next),
                });
        },
    }),
} satisfies Meta<typeof AppCheckbox>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {};
export const Checked: Story = { args: { modelValue: true } as Story['args'] };
export const WithHint: Story = { args: { hint: 'One email, right after the payment.' } };
// The hint is muted text; in a raised card (a sign-in form) its background is --surface-raised, the lighter of the two dark surfaces.
export const WithHintOnRaisedSurface: Story = {
    args: { hint: 'Do not use this on a shared computer.' },
    render: (args) => ({
        setup() {
            const checked = ref(false);
            return () =>
                h(AppCard, { variant: 'raised' }, () =>
                    h(AppCheckbox, { ...args, modelValue: checked.value, 'onUpdate:modelValue': (next: boolean) => (checked.value = next) }),
                );
        },
    }),
};
export const Invalid: Story = {
    args: { label: 'I accept the terms', error: 'You must accept the terms to continue.' },
};
export const Disabled: Story = { args: { disabled: true, hint: 'Not available for this plan.' } };
export const DisabledChecked: Story = { args: { disabled: true, modelValue: true } as Story['args'] };
/** The caller's own description and invalid state are kept, joined with the hint and the error. */
export const CallerDescribedBy: Story = {
    render: (args) => ({
        setup: () => () =>
            h('div', [
                h('p', { id: 'story-terms-note' }, 'The terms changed on 1 December.'),
                h(AppCheckbox, { ...args, 'aria-describedby': 'story-terms-note', 'aria-invalid': 'true' }),
            ]),
    }),
};
export const CallerDescribedByWithHint: Story = { ...CallerDescribedBy, args: { hint: 'One email, right after the payment.' } };
export const LabelWithLink: Story = {
    render: (args) => ({
        setup: () => () =>
            h(AppCheckbox, { ...args, label: undefined }, { label: () => ['I accept the ', h('a', { href: '#terms' }, 'terms of service')] }),
    }),
};
