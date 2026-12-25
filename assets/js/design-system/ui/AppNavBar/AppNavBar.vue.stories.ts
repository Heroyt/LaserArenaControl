import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import czech from '../../../../flags/Czech Republic.png';
import french from '../../../../flags/France.png';
import german from '../../../../flags/Germany.png';
import slovak from '../../../../flags/Slovakia.png';
import spanish from '../../../../flags/Spain.png';
import ukrainian from '../../../../flags/Ukraine.png';
import british from '../../../../flags/United States Of America.png';
import { compare, row, stack, themes } from '../../stories/lac';
import tabs from '../../stories/today/drawer-tabs.png';
import header from '../../stories/today/header.png';
import languageMenu from '../../stories/today/language-menu.png';
import settingsMenu from '../../stories/today/settings-menu.png';
import sidePanel from '../../stories/today/side-panel.png';
import '../AppButton/AppButton.css';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import '../AppDialog/AppDialog.css';
import '../AppDrawer/AppDrawer.css';
import AppDrawer from '../AppDrawer/AppDrawer.vue';
import AppDrawerTab from '../AppDrawerTab/AppDrawerTab.vue';
import AppLanguageMenu from '../AppLanguageMenu/AppLanguageMenu.vue';
import AppThemeSwitch from '../AppThemeSwitch/AppThemeSwitch.vue';
import AppNavBar from './AppNavBar.vue';
import type { NavItem } from './types';

/** The seven languages with the flags the server shows. */
const languages = [
    { id: 'cs', country: 'Czech Republic', flag: czech, current: true },
    { id: 'sk', country: 'Slovakia', flag: slovak, current: false },
    { id: 'en', country: 'United Kingdom', flag: british, current: false },
    { id: 'de', country: 'Germany', flag: german, current: false },
    { id: 'fr', country: 'France', flag: french, current: false },
    { id: 'es', country: 'Spain', flag: spanish, current: false },
    { id: 'uk', country: 'Ukraine', flag: ukrainian, current: false },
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
    render: () => ({ setup: () => () => stack([themes((theme) => bar('100%', theme), '80rem'), bar('26rem'), row(drawerTabs()), h(drawer)]) }),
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

/** The open panel and menus in the page, so that they can stand beside today's. */
const openPanel = () =>
    h(
        'dialog',
        {
            class: 'app-dialog app-drawer',
            open: true,
            'data-size': 's',
            'aria-label': 'Připravené hry',
            style: { position: 'static', margin: 0, blockSize: '26rem' },
        },
        [
            h('div', { class: 'app-dialog__header' }, [
                h('h2', { class: 'app-dialog__title' }, 'Připravené hry'),
                h('button', { type: 'button', class: 'app-button', 'data-variant': 'ghost', 'data-size': 's', 'aria-label': 'Zavřít' }, '×'),
            ]),
            h('div', { class: 'app-dialog__body' }, [h('p', 'Žádné připravené hry.')]),
        ],
    );
const openSettings = () =>
    h('div', { class: 'app-nav-bar', 'data-wide': 'true', style: { background: 'transparent', alignItems: 'flex-start', padding: 0 } }, [
        h(
            'ul',
            { class: 'app-nav-bar__sub', popover: 'manual', style: { display: 'block', position: 'static' } },
            ['Obecné', 'Systémy lasergame', 'Výsledková tabule', 'Herní módy', 'Tisk', 'Hudba', 'Tipy', 'Skupiny', 'Stoly', 'Turnaje'].map((label) =>
                h('li', [h('a', { class: 'app-nav-bar__link', href: '#' }, label)]),
            ),
        ),
    ]);
const openLanguages = () =>
    h('div', { class: 'app-language-menu' }, [
        h(
            'ul',
            { class: 'app-language-menu__list', popover: 'manual', style: { display: 'block', position: 'static' } },
            languages
                .slice(1)
                .map((language) =>
                    h('li', [
                        h('button', { type: 'button', class: 'app-language-menu__item', 'aria-label': language.country }, [
                            h('img', { src: language.flag, alt: language.country, width: 32, height: 32 }),
                        ]),
                    ]),
                ),
        ),
    ]);
export const OtevreneNabidky: Story = {
    name: 'Otevřený panel a nabídky: dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Boční panel, nabídka Nastavení, jazyky',
                [
                    { src: sidePanel, scale: 2 },
                    { src: settingsMenu, scale: 2 },
                    { src: languageMenu, scale: 2 },
                ],
                () => row([openPanel(), openSettings(), openLanguages()], '2rem'),
            ),
    }),
};
