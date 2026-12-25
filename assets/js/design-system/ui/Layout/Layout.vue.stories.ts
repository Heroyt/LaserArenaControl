import type { Meta, StoryObj } from '@storybook/vue3';
import { h, type VNodeChild } from 'vue';

// The layout primitives are classes (`layout.css`), written straight into markup. The placeholders are plain elements whose look comes from the base layer only.
const items = (count: number): VNodeChild[] => Array.from({ length: count }, (_, index) => h('p', `Item ${index + 1}`));

const meta = {
    title: 'Layout/Classes',
    // Rendered by Vue also where the Storybook framework is @storybook-astro/framework (the Astro projects); other frameworks ignore it.
    parameters: { renderer: 'vue' },
} satisfies Meta;

export default meta;
type Story = StoryObj<typeof meta>;

export const Stack: Story = {
    render: () => ({ setup: () => () => h('div', { class: 'app-stack', 'data-gap': 'm' }, [h('h2', 'A stack'), ...items(3)]) }),
};

// A stack without data-gap keeps the default gap inside a stack that has one: the options of a primitive do not reach the ones nested in it.
export const NestedStacks: Story = {
    render: () => ({
        setup: () => () =>
            h('div', { class: 'app-stack', 'data-gap': 'xl' }, [
                h('h2', 'An extra large gap between these'),
                h('div', { class: 'app-stack' }, [h('p', 'A nested stack'), h('p', 'with the default gap')]),
                h('div', { class: 'app-cluster' }, [h('p', 'and a nested cluster'), h('p', 'with the default gap')]),
            ]),
    }),
};

export const Cluster: Story = {
    render: () => ({
        setup: () => () => h('div', { class: 'app-cluster', 'data-gap': 's', 'data-justify': 'between' }, items(5)),
    }),
};

export const Grid: Story = {
    render: () => ({
        setup: () => () => h('div', { class: 'app-grid', 'data-gap': 'l', 'data-min': 'm' }, items(6)),
    }),
};

// As many columns as fit; `data-columns="1 2 3"` is one column, two from the medium breakpoint and three from the large one.
export const GridWithColumns: Story = {
    render: () => ({
        setup: () => () => h('div', { class: 'app-grid', 'data-columns': '1 2 3' }, items(6)),
    }),
};

export const GridWithTwoNumbers: Story = {
    render: () => ({
        setup: () => () => h('div', { class: 'app-grid', 'data-columns': '2 4' }, items(8)),
    }),
};

export const Sidebar: Story = {
    render: () => ({
        setup: () => () =>
            h('div', { class: 'app-sidebar', 'data-gap': 'l' }, [
                h('nav', { class: 'app-sidebar__side' }, 'Side column'),
                h('main', { class: 'app-sidebar__content' }, 'Content column'),
            ]),
    }),
};

export const SidebarAtTheEnd: Story = {
    render: () => ({
        setup: () => () =>
            h('div', { class: 'app-sidebar', 'data-gap': 'l' }, [
                h('main', { class: 'app-sidebar__content' }, 'Content column'),
                h('aside', { class: 'app-sidebar__side' }, 'Side column'),
            ]),
    }),
};

export const Center: Story = {
    render: () => ({
        setup: () => () =>
            h('div', { class: 'app-center', 'data-width': 'narrow', 'data-text': 'center' }, [
                h('h2', 'A centred column'),
                h('p', 'Narrow, with a gutter.'),
            ]),
    }),
};
