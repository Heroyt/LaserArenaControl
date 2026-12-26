import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { compare, stack, themes } from '../../stories/lac';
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
                'Výběr herního módu a stolu',
                [
                    { src: modeSelect, scale: 2 },
                    { src: systemSelect, scale: 2 },
                ],
                () =>
                    stack([
                        h('div', [
                            select({ label: 'Herní mód:', options: [{ value: 1, label: 'Team deathmatch' }] }, true),
                            h('div', { style: { color: 'var(--text-muted)' } }, 'Klasická týmová hra.'),
                        ]),
                        h('div', { style: { inlineSize: '8rem' } }, [
                            h(AppSelect, { label: 'Stůl', floating: true, options: [{ value: 1, label: 'Bez stolu' }], modelValue: 1 }),
                        ]),
                    ]),
            ),
    }),
};
export const PoradiSkupin: Story = {
    name: 'Pořadí se skupinami',
    render: () => ({
        setup: () => () =>
            h(AppSelect, {
                label: 'Hudební mód',
                modelValue: 'intro',
                options: [
                    { value: 'intro', label: 'Intro' },
                    { value: 'r1', label: 'Rock 1', group: 'Rock' },
                    { value: 'r2', label: 'Rock 2', group: 'Rock' },
                    { value: 'outro', label: 'Outro' },
                ],
            }),
    }),
};
