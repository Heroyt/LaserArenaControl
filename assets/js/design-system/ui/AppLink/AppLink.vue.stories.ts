import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppLink from './AppLink.vue';

const meta = {
    title: 'Components/AppLink',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppLink,
    args: { href: '#target', variant: 'plain', buttonVariant: 'primary', size: 'm' },
    argTypes: {
        variant: { control: 'inline-radio', options: ['plain', 'button'] },
        buttonVariant: { control: 'select', options: ['primary', 'secondary', 'ghost', 'danger'] },
        size: { control: 'inline-radio', options: ['s', 'm', 'l'] },
    },
    render: (args) => ({ setup: () => () => h(AppLink, args, () => 'Read the guide') }),
} satisfies Meta<typeof AppLink>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Plain: Story = {};
export const Current: Story = {
    render: (args) => ({ setup: () => () => h(AppLink, { ...args, 'aria-current': 'page' }, () => 'You are here') }),
};
export const ButtonLike: Story = { args: { variant: 'button' } };
export const ButtonLikeSecondary: Story = { args: { variant: 'button', buttonVariant: 'secondary' } };

/** `as` takes a component: the router's link renders instead of the `<a>` and receives `href` and the attributes. */
export const AsComponent: Story = {
    render: (args) => ({
        setup: () => {
            const RouterLinkStandIn = (props: { href?: string }, { slots }: { slots: { default?: () => unknown } }) =>
                h('a', { href: props.href, 'data-router-link': '' }, slots.default?.() as never);
            return () => h('div', { class: 'app-cluster' }, [h(AppLink, { ...args, as: RouterLinkStandIn }, () => 'Through a component')]);
        },
    }),
};
