import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref } from 'vue';
import { groups, groupsLong, prepared, preparedLong, tables, tablesLong } from '../../stories/drawersData';
import { compare, darkPage, inLanguage, storyFrame, teams } from '../../stories/lac';
import today from '../../stories/today/drawer-tabs.png';
import AppGroups from '../AppGroups/AppGroups.vue';
import AppPreparedGames from '../AppPreparedGames/AppPreparedGames.vue';
import AppTablePlan from '../AppTablePlan/AppTablePlan.vue';
import type { DrawerId } from '../gameTypes';
import AppGameDrawers from './AppGameDrawers.vue';

const drawers = (initially: DrawerId | null = null, ids: DrawerId[] = ['prepared', 'groups', 'tables'], long = false) =>
    h(
        defineComponent({
            setup() {
                const open = ref<DrawerId | null>(initially);
                return () =>
                    h(
                        AppGameDrawers,
                        { drawers: ids, open: open.value, 'onUpdate:open': (value: DrawerId | null) => (open.value = value) },
                        {
                            prepared: () => h(AppPreparedGames, { games: long ? preparedLong : prepared, teams }),
                            groups: () => h(AppGroups, { groups: long ? groupsLong : groups, vests: 12, teams }),
                            tables: () => h(AppTablePlan, { tables: long ? tablesLong : tables, selected: 11 }),
                        },
                    );
            },
        }),
    );

const meta = { title: 'LAC/Nová hra/AppGameDrawers', parameters: { layout: 'fullscreen' } } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Zalozky: Story = { name: 'Záložky', render: () => ({ setup: () => () => drawers() }) };
export const Pripravene: Story = { name: 'Připravené otevřené', render: () => ({ setup: () => () => drawers('prepared') }) };
export const Skupiny: Story = { name: 'Skupiny otevřené', render: () => ({ setup: () => () => drawers('groups') }) };
export const Stoly: Story = { name: 'Stoly otevřené', render: () => ({ setup: () => () => drawers('tables') }) };
export const DlouhePripravene: Story = {
    name: 'Dlouhé texty: připravené',
    render: () => ({ setup: () => () => drawers('prepared', undefined, true) }),
};
export const DlouheSkupiny: Story = { name: 'Dlouhé texty: skupiny', render: () => ({ setup: () => () => drawers('groups', undefined, true) }) };
export const DlouheStoly: Story = { name: 'Dlouhé texty: stoly', render: () => ({ setup: () => () => drawers('tables', undefined, true) }) };
export const NemeckeSkupiny: Story = { name: 'Skupiny německy', render: () => ({ setup: () => () => inLanguage('de_DE', () => drawers('groups')) }) };
export const Tmave: Story = { name: 'Tmavě', render: () => ({ setup: () => () => darkPage(() => drawers('groups')) }) };
export const Nemecky: Story = { name: 'Německy', render: () => ({ setup: () => () => inLanguage('de_DE', () => drawers()) }) };
export const BezSkupin: Story = { name: 'Jen připravené (bez skupin a stolů)', render: () => ({ setup: () => () => drawers(null, ['prepared']) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Záložky na pravém okraji okna', [{ src: today, scale: 2 }], () =>
                storyFrame('lac-nová-hra-appgamedrawers--zalozky', 600, 440, 'Nové záložky'),
            ),
    }),
};
