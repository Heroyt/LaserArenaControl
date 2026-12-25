import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppSkipLink from './AppSkipLink.vue';

const meta = {
    title: 'Components/AppSkipLink',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue', docs: { description: { component: 'Visible only while it has the focus: press Tab once.' } } },
    component: AppSkipLink,
} satisfies Meta<typeof AppSkipLink>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
    render: () => ({
        setup: () => () => [h(AppSkipLink, null, () => 'Skip to content'), h('main', { id: 'main', tabindex: -1 }, [h('h1', 'Content')])],
    }),
};
