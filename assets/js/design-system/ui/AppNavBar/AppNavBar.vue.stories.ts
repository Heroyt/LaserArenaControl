import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, row, stack, themes } from '../../stories/lac';
import tabs from '../../stories/today/drawer-tabs.png';
import header from '../../stories/today/header.png';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppDrawer from '../AppDrawer/AppDrawer.vue';
import AppDrawerTab from '../AppDrawerTab/AppDrawerTab.vue';
import AppLanguageMenu from '../AppLanguageMenu/AppLanguageMenu.vue';
import AppThemeSwitch from '../AppThemeSwitch/AppThemeSwitch.vue';
import AppNavBar from './AppNavBar.vue';
import type { NavItem } from './types';

const flag = (name: string) =>
    `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="${name}"/></svg>`)}`;
const languages = [
    { id: 'cs', country: 'Czech Republic', flag: flag('#d7141a'), current: true },
    { id: 'de', country: 'Germany', flag: flag('#333'), current: false },
];
const items: NavItem[] = [
    { label: 'Nová hra', href: '/', icon: 'fa-solid fa-plus', current: true },
    { label: 'Hry', href: '/list', icon: 'fa-solid fa-list' },
    { label: 'Tisk', href: '/results', icon: 'fa-solid fa-print' },
    { label: 'Výsledková tabule', icon: 'fa-solid fa-display', children: [{ label: 'Obrazovka 1', href: '/gate' }] },
    { label: 'Registrovaní hráči', href: '/players', icon: 'fa-solid fa-users' },
    { label: 'Turnaje', href: '/tournament', icon: 'fa-solid fa-trophy' },
    {
        label: 'Nastavení',
        icon: 'fa-solid fa-gear',
        children: [
            { label: 'Obecné', href: '/settings' },
            { label: 'Stav vest', href: '/settings/packs' },
        ],
    },
    { label: 'Systém', icon: 'fa-solid fa-server', children: [{ label: 'Restart', href: '/restart' }] },
];
const bar = (width = '100%', theme: 'light' | 'dark' = 'light') =>
    h('div', { style: { inlineSize: width, maxInlineSize: '100%' } }, [
        h(AppNavBar, { brand: 'LaserArenaControl', items }, { actions: () => [h(AppThemeSwitch, { theme }), h(AppLanguageMenu, { languages })] }),
    ]);
const drawerTabs = () => [
    h(AppDrawerTab, { label: 'Připravené', icon: 'clipboard-list', color: 'danger' }),
    h(AppDrawerTab, { label: 'Skupiny', icon: 'people-group', color: 'primary' }),
    h(AppDrawerTab, { label: 'Stoly', icon: 'chair', color: 'purple' }),
];
const drawer = {
    setup() {
        const open = ref(false);
        return () =>
            h('div', [
                h(AppColorButton, { onClick: () => (open.value = true) }, () => 'Otevřít panel'),
                h(
                    AppDrawer,
                    { title: 'Připravené hry', size: 's', open: open.value, 'onUpdate:open': (value: boolean) => (open.value = value) },
                    () => h('p', 'Žádné připravené hry.'),
                ),
            ]);
    },
};

const meta = { title: 'LAC/Skelet/AppNavBar' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({ setup: () => () => stack([themes(() => bar(), '80rem'), bar('26rem'), row(drawerTabs()), h(drawer)]) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Hlavička a záložky bočních panelů',
                [
                    { src: header, scale: 2 },
                    { src: tabs, scale: 2 },
                ],
                () => stack([bar('100rem'), stack(drawerTabs(), '0')]),
            ),
    }),
};
