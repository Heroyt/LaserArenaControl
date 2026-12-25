import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, readable, readableThemes, stack, themes } from '../../stories/lac';
import modeSelect from '../../stories/today/mode-select.png';
import systemSelect from '../../stories/today/system-select.png';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppSelect from './AppSelect.vue';

const modes = ['Team Deathmatch', 'CSGO', 'Sólo DM', 'Zombie přežití s velmi dlouhým názvem herního módu, který se nevejde do pole'].map(
    (label, i) => ({ value: i, label }),
);
const many = Array.from({ length: 40 }, (_, i) => ({ value: i, label: `Skladba ${i + 1}`, group: i < 20 ? 'Rychlé' : 'Pomalé' }));
const shuffle = () => h(AppColorButton, { color: 'purple', icon: 'shuffle', label: 'Náhodný mód' });
const select = (props: Record<string, unknown>, attached = false) =>
    h('div', { style: { inlineSize: '20rem', maxInlineSize: '100%' } }, [
        h(AppSelect, { label: 'Herní mód', options: modes, modelValue: 1, ...props }, attached ? { after: shuffle } : undefined),
    ]);

const meta = { title: 'LAC/Základ/AppSelect' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    select({ label: 'Normální' }),
                    select({ label: 'S tlačítkem' }, true),
                    select({ label: 'Plovoucí popisek', floating: true }),
                    select({ label: 'Vypnuto', disabled: true }),
                    select({ label: 'Načítání', loading: true }),
                    select({ label: 'Chyba', error: 'Vyberte herní mód.' }),
                    select({ label: 'Prázdný seznam', options: [], modelValue: null }),
                    select({ label: 'Dlouhá hodnota', modelValue: 3 }),
                    select({ label: 'Mnoho položek ve skupinách', options: many, modelValue: 0 }),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Výběr herního módu a systému',
                [
                    { src: modeSelect, scale: 1.25 },
                    { src: systemSelect, scale: 1 },
                ],
                () =>
                    stack([
                        select({ label: 'Herní mód:' }, true),
                        select({ label: 'Systém LG', floating: true, options: [{ value: 1, label: 'Evo5' }] }),
                    ]),
            ),
    }),
};

const failed = () => select({ label: 'Chyba', error: 'Vyberte herní mód.' });
export const StavyCitelne: Story = {
    name: 'Stavy, čitelnější',
    render: () => ({
        setup: () => () =>
            readableThemes(() => stack([select({ label: 'Normální' }, true), select({ label: 'Plovoucí popisek', floating: true }), failed()])),
    }),
};
export const Citelnejsi: Story = {
    name: 'Dnes | nově | čitelnější',
    render: () => ({ setup: () => () => compare('Chyba u pole', [], failed, () => readable(failed())) }),
};
