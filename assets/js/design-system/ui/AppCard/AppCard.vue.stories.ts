import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppButton from '../AppButton/AppButton.vue';
import AppCard from './AppCard.vue';

const meta = {
    title: 'Components/AppCard',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
    component: AppCard,
    // A card in a grid of three columns, as on a site.
    decorators: [(story) => ({ render: () => h('div', { class: 'app-grid', 'data-columns': '1 2 3' }, [h('div', [h(story())])]) })],
    args: { variant: 'outlined', as: 'article' },
    argTypes: { variant: { control: 'inline-radio', options: ['outlined', 'raised'] } },
} satisfies Meta<typeof AppCard>;

export default meta;
type Story = StoryObj<typeof meta>;

const heading = () => h('h2', 'Team plan');
const body = () => h('p', 'Up to ten members, shared projects and a monthly invoice.');
const footer = () =>
    h('div', { class: 'app-cluster', 'data-justify': 'end' }, [
        h(AppButton, { variant: 'secondary' }, () => 'Compare'),
        h(AppButton, () => 'Choose'),
    ]);

export const Outlined: Story = {
    render: (args) => ({ setup: () => () => h(AppCard, args, { heading, default: body, footer }) }),
};
export const Raised: Story = {
    args: { variant: 'raised' },
    render: (args) => ({ setup: () => () => h(AppCard, args, { heading, default: body, footer }) }),
};
export const BodyOnly: Story = {
    render: (args) => ({ setup: () => () => h(AppCard, args, { default: body }) }),
};
export const HeadingOnly: Story = {
    render: (args) => ({ setup: () => () => h(AppCard, args, { heading, default: body }) }),
};
