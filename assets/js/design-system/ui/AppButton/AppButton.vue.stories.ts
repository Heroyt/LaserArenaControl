import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppButton from './AppButton.vue';

const meta = {
    title: 'Components/AppButton',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppButton,
    args: { variant: 'primary', size: 'm', disabled: false, loading: false },
    argTypes: {
        variant: { control: 'select', options: ['primary', 'secondary', 'ghost', 'danger'] },
        size: { control: 'inline-radio', options: ['s', 'm', 'l'] },
    },
    render: (args) => ({ setup: () => () => h(AppButton, args, () => 'Save changes') }),
} satisfies Meta<typeof AppButton>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Primary: Story = {};
export const Secondary: Story = { args: { variant: 'secondary' } };
export const Ghost: Story = { args: { variant: 'ghost' } };
export const Danger: Story = { args: { variant: 'danger' } };
export const Disabled: Story = { args: { disabled: true } };
export const Loading: Story = { args: { loading: true } };
export const AsLink: Story = { args: { href: '#target' } };
export const DisabledLink: Story = { args: { href: '#target', disabled: true } };

export const Sizes: Story = {
    render: () => ({
        setup: () => () =>
            h('div', { class: 'app-cluster' }, [
                h(AppButton, { size: 's' }, () => 'Small'),
                h(AppButton, { size: 'm' }, () => 'Medium'),
                h(AppButton, { size: 'l' }, () => 'Large'),
            ]),
    }),
};
