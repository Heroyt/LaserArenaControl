import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref } from 'vue';
import { langText } from '../../../copy';
import { caption, darkPage, inLanguage, stack } from '../../stories/lac';
import AppCollapse from './AppCollapse.vue';

const one = (props: Record<string, unknown> = {}, initially = false, lines = 1) =>
    h(
        defineComponent({
            setup() {
                const open = ref(initially);
                return () =>
                    h(
                        AppCollapse,
                        {
                            label: langText('setup.variations'),
                            openIcon: 'eye',
                            closedIcon: 'eye-slash',
                            ...props,
                            open: open.value,
                            'onUpdate:open': (value: boolean) => (open.value = value),
                        },
                        () => [...Array.from({ length: lines }, (_, i) => h('p', `Nastavení ${i + 1}`)), h('button', { type: 'button' }, 'Uvnitř')],
                    );
            },
        }),
    );

const meta = { title: 'LAC/Základ/AppCollapse' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            stack([
                caption('Sbalené'),
                one(),
                caption('Rozbalené, líný obsah'),
                one({ lazy: true }, true),
                caption('Dlouhý obsah'),
                one({}, true, 12),
                caption('Nedostupné'),
                one({ disabled: true }),
                caption('Barvy'),
                one({ color: 'primary' }, true),
                one({ color: 'purple' }),
                caption('Německy'),
                inLanguage('de_DE', () => one({}, true)),
            ]),
    }),
};
export const Jeden: Story = { name: 'Jeden', render: () => ({ setup: () => () => one({ lazy: true }) }) };
export const Tmavy: Story = { name: 'Tmavý', render: () => ({ setup: () => () => darkPage(() => stack([one(), one({}, true, 3)])) }) };
