import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { groups, groupsLong, logged } from '../../stories/drawersData';
import { caption, compare, inLanguage, panel, stack, teams, themes } from '../../stories/lac';
import todayTeams from '../../stories/today/drawer-groups-teams.png';
import today from '../../stories/today/drawer-groups.png';
import type { GroupSelection } from '../gameTypes';
import AppGroups from './AppGroups.vue';

const list = (items = groups, vests = 12, log?: (entry: string) => void) =>
    h(AppGroups, {
        groups: items,
        vests,
        teams,
        onCreate: (name: string) => log?.(`create ${name}`),
        onRename: (id: number, name: string) => log?.(`rename ${id} ${name}`),
        onDisable: (id: number) => log?.(`disable ${id}`),
        onLoadPlayers: (selection: GroupSelection) => log?.(`load ${selection.id} ${JSON.stringify(selection.players)}`),
        onDetail: (id: number) => log?.(`detail ${id}`),
    });

/** Opens the first card of every list of the sample. */
const openCards = async (canvas: HTMLElement) => {
    for (const root of canvas.querySelectorAll('[data-open]')) root.querySelector<HTMLButtonElement>('[data-action="players"]')?.click();
};

const meta = { title: 'LAC/Nová hra/AppGroups' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Zavřené karty'),
                    panel('37.5rem', list()),
                    caption('Otevřená karta, víc hráčů než vest (4)'),
                    h('div', { 'data-open': '', style: { inlineSize: '100%' } }, [panel('37.5rem', list(groups, 4))]),
                    caption('Dlouhé texty, skupina bez hráčů'),
                    h('div', { 'data-open': '', style: { inlineSize: '100%' } }, [panel('17rem', list(groupsLong, 12))]),
                    caption('Žádná skupina'),
                    panel('37.5rem', list([])),
                    caption('Německy'),
                    inLanguage('de_DE', () => panel('25rem', list(groups))),
                ]),
            ),
    }),
    play: async ({ canvasElement }) => openCards(canvasElement),
};
export const Tymy: Story = {
    name: 'Pohled týmů',
    render: () => ({
        setup: () => () => themes(() => h('div', { 'data-teams': '', style: { inlineSize: '100%' } }, [panel('37.5rem', list(groups))])),
    }),
    play: async ({ canvasElement }) => {
        for (const root of canvasElement.querySelectorAll('[data-teams]')) {
            root.querySelector<HTMLButtonElement>('[data-action="players"]')?.click();
            await new Promise((resolve) => setTimeout(resolve));
            root.querySelector<HTMLButtonElement>('.app-group-card__switch')?.click();
        }
    },
};
export const Udalosti: Story = {
    name: 'Události',
    render: () => ({
        setup: () => {
            const items = ref(groups);
            return () =>
                logged((log) =>
                    panel(
                        '37.5rem',
                        list(items.value, 4, (entry) => {
                            log(entry);
                            if (entry.startsWith('disable ')) items.value = items.value.filter((group) => `disable ${group.id}` !== entry);
                        }),
                    ),
                );
        },
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            h('div', { style: { display: 'grid', gap: '1rem' } }, [
                compare('Skupiny: hráči', [{ src: today, scale: 1 }], () =>
                    h('div', { 'data-open': '', style: { inlineSize: '37.5rem' } }, [list()]),
                ),
                compare('Skupiny: týmy', [{ src: todayTeams, scale: 1 }], () =>
                    h('div', { 'data-teams': '', style: { inlineSize: '37.5rem' } }, [list()]),
                ),
            ]),
    }),
    play: async ({ canvasElement }) => {
        await openCards(canvasElement);
        const root = canvasElement.querySelector('[data-teams]');
        root?.querySelector<HTMLButtonElement>('[data-action="players"]')?.click();
        await new Promise((resolve) => setTimeout(resolve));
        root?.querySelector<HTMLButtonElement>('.app-group-card__switch')?.click();
    },
};
export const Prejmenovani: Story = {
    name: 'Přejmenování',
    render: () => ({
        setup: () => {
            const items = ref(groups);
            return () =>
                logged((log) =>
                    panel(
                        '37.5rem',
                        list(items.value, 4, (entry) => {
                            log(entry);
                            // The page takes the new name once it is saved; a name starting with "Chyba" is refused.
                            const [, id, name] = /^rename (\d+) (.*)$/.exec(entry) ?? [];
                            if (id && !name!.startsWith('Chyba'))
                                items.value = items.value.map((group) => (String(group.id) === id ? { ...group, name: name! } : group));
                        }),
                    ),
                );
        },
    }),
};
