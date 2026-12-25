import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppAlert from './AppAlert.vue';

const meta = {
    title: 'Components/AppAlert',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppAlert,
    args: { tone: 'info', title: 'Heads up' },
    argTypes: { tone: { control: 'inline-radio', options: ['info', 'success', 'warning', 'danger'] } },
    render: (args) => ({
        setup: () => () => h(AppAlert, args, () => 'Your changes are saved as a draft until you publish them.'),
    }),
} satisfies Meta<typeof AppAlert>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Info: Story = {};
export const Success: Story = { args: { tone: 'success', title: 'Saved' } };
export const Warning: Story = { args: { tone: 'warning', title: 'Almost full' } };
export const Danger: Story = { args: { tone: 'danger', title: 'Payment failed' } };
export const WithoutTitle: Story = { args: { title: undefined } };

export const Tones: Story = {
    render: () => ({
        setup: () => () =>
            h(
                'div',
                { class: 'app-stack', 'data-gap': 's' },
                (['info', 'success', 'warning', 'danger'] as const).map((tone) =>
                    h(AppAlert, { tone, title: tone }, () => `A message in the ${tone} tone.`),
                ),
            ),
    }),
};
