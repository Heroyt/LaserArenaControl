/** The whole new game page from its components, filled with test data, at the width it is given. */
import { computed, defineComponent, h, onBeforeUnmount, ref, shallowRef } from 'vue';
import '../../layouts/StaffLayout.css';
import AppClearAll from '../ui/AppClearAll/AppClearAll.vue';
import AppDownloadDialog from '../ui/AppDownloadDialog/AppDownloadDialog.vue';
import AppGameControls from '../ui/AppGameControls/AppGameControls.vue';
import AppGameDrawers from '../ui/AppGameDrawers/AppGameDrawers.vue';
import AppGameTimer from '../ui/AppGameTimer/AppGameTimer.vue';
import AppGatesButtons from '../ui/AppGatesButtons/AppGatesButtons.vue';
import AppGroupDetail from '../ui/AppGroupDetail/AppGroupDetail.vue';
import { cancelPaid, markPaid, setPriceGroup } from '../ui/AppGroupDetail/payments';
import AppGroups from '../ui/AppGroups/AppGroups.vue';
import AppGroupSelect from '../ui/AppGroupSelect/AppGroupSelect.vue';
import AppHelpButton from '../ui/AppHelpButton/AppHelpButton.vue';
import AppHelpDrawer from '../ui/AppHelpDrawer/AppHelpDrawer.vue';
import AppHideResults from '../ui/AppHideResults/AppHideResults.vue';
import AppLastGames from '../ui/AppLastGames/AppLastGames.vue';
import AppLivePanel from '../ui/AppLivePanel/AppLivePanel.vue';
import AppMaxSkill from '../ui/AppMaxSkill/AppMaxSkill.vue';
import AppModeSelect from '../ui/AppModeSelect/AppModeSelect.vue';
import AppMusicModes from '../ui/AppMusicModes/AppMusicModes.vue';
import AppMusicSelect from '../ui/AppMusicSelect/AppMusicSelect.vue';
import AppNavBar from '../ui/AppNavBar/AppNavBar.vue';
import AppNewGameLayout from '../ui/AppNewGameLayout/AppNewGameLayout.vue';
import AppPackNotice from '../ui/AppPackNotice/AppPackNotice.vue';
import AppPreparedGames from '../ui/AppPreparedGames/AppPreparedGames.vue';
import AppPrintControls from '../ui/AppPrintControls/AppPrintControls.vue';
import AppRandomTeams from '../ui/AppRandomTeams/AppRandomTeams.vue';
import AppSystemSelect from '../ui/AppSystemSelect/AppSystemSelect.vue';
import AppTablePlan from '../ui/AppTablePlan/AppTablePlan.vue';
import AppTableSelect from '../ui/AppTableSelect/AppTableSelect.vue';
import AppTeamNames from '../ui/AppTeamNames/AppTeamNames.vue';
import AppThemeSwitch from '../ui/AppThemeSwitch/AppThemeSwitch.vue';
import AppUserSearch from '../ui/AppUserSearch/AppUserSearch.vue';
import AppVariations from '../ui/AppVariations/AppVariations.vue';
import AppVestList from '../ui/AppVestList/AppVestList.vue';
import type { DrawerId, GroupChoice, PlayerEntry, TeamKey } from '../ui/gameTypes';
import { allPriceGroups, cards, groups, paymentFixture, prepared, priceGroups, searchResults, snapshot, tables } from './drawersData';
import { teams } from './lac';

const vests = Array.from({ length: 20 }, (_, i) => ({
    num: i + 1,
    type: i < 11 ? ('vest' as const) : ('gun' as const),
    status: i === 2 ? ('playable' as const) : i === 17 ? ('broken' as const) : ('ok' as const),
    info: i === 2 || i === 17 ? 'Testovací poznámka' : '',
}));
const names = ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Maximilián', 'Hotel'];
const entry = (name = '', team: TeamKey | null = null): PlayerEntry => ({
    name,
    team,
    skill: 1,
    vip: false,
    birthday: false,
    registered: false,
});

export const NewGamePage = defineComponent({
    props: {
        /** The page as staff see it: the header, the tabs and, during a game, the live panel. Off: the form alone. */
        shell: { type: Boolean, default: false },
        /** A game is running: stop is enabled and the live panel shows it. */
        playing: { type: Boolean, default: false },
        drawer: { type: String as () => DrawerId | null, default: null },
        notice: { type: Boolean, default: false },
        dark: { type: Boolean, default: false },
    },
    setup(props) {
        const drawer = ref<DrawerId | null>(props.drawer);
        const help = ref(false);
        const detail = ref<string | null>(null);
        const payments = shallowRef(paymentFixture());
        const searching = ref<number | null>(null);
        const query = ref('');
        const overview = ref(false);
        const dismissed = ref(false);
        const theme = ref<'light' | 'dark'>(props.dark ? 'dark' : 'light');
        if (props.dark) {
            document.documentElement.dataset.theme = 'dark';
            onBeforeUnmount(() => delete document.documentElement.dataset.theme);
        }
        const live = snapshot();
        const players = ref<Record<number, PlayerEntry>>(Object.fromEntries(names.map((name, i) => [i + 1, entry(name, (i % 2) as TeamKey)])));
        const teamName = ref<Record<number, string>>(Object.fromEntries(teams.map((team) => [team.key, team.defaultName])));
        const counted = computed(() =>
            teams.flatMap((team) => {
                const count = Object.values(players.value).filter((player) => player.name && player.team === team.key).length;
                return count ? [{ ...team, count, name: teamName.value[team.key]! }] : [];
            }),
        );
        const hide = ref(false);
        const table = ref<number | null>(null);
        const group = ref<GroupChoice>(null);
        const max = ref<3 | 6>(3);
        const mode = ref(1);
        const open = ref(false);
        const chosen = ref<Record<string, string>>({ 1: '-0', 2: '-0' });
        const music = ref('1');
        const grouped = ref(false);
        const usePlaylist = ref(false);
        const random = ref<TeamKey[]>([0, 1]);
        const set = (num: number, patch: Partial<PlayerEntry>) =>
            (players.value = { ...players.value, [num]: { ...(players.value[num] ?? entry()), ...patch } });

        const form = () =>
            h(AppNewGameLayout, null, {
                hideResults: () => h(AppHideResults, { modelValue: hide.value, 'onUpdate:modelValue': (v: boolean) => (hide.value = v) }),
                system: () =>
                    h(AppSystemSelect, {
                        systems: [
                            { id: 1, name: 'Evo5' },
                            { id: 2, name: 'Evo6' },
                        ],
                        modelValue: 2,
                    }),
                controls: () => h(AppGameControls, { status: props.playing ? 'PLAYING' : 'STANDBY' }),
                games: () => h(AppLastGames, { games: [] }),
                print: () => h(AppPrintControls, { actions: ['Testovací obrazovka'] }),
                mode: () =>
                    h(AppModeSelect, {
                        plain: true,
                        modes: [
                            { id: 1, label: 'Team deathmatch', description: 'Klasická týmová hra.' },
                            { id: 2, label: 'Deathmatch', description: 'Každý hraje sám za sebe.' },
                        ],
                        modelValue: mode.value,
                        'onUpdate:modelValue': (v: number) => (mode.value = v),
                    }),
                music: () =>
                    h(AppMusicSelect, {
                        options: [
                            { value: '1', name: 'Skladba 1', group: null },
                            { value: '2', name: 'Skladba 2', group: null },
                        ],
                        playlists: [{ id: 1, name: 'Playlist A' }],
                        value: music.value,
                        playlistId: 1,
                        grouped: grouped.value,
                        usePlaylist: usePlaylist.value,
                        'onUpdate:value': (v: string) => (music.value = v),
                        'onUpdate:grouped': (v: boolean) => (grouped.value = v),
                        'onUpdate:usePlaylist': (v: boolean) => (usePlaylist.value = v),
                        onOverview: () => (overview.value = true),
                    }),
                variations: () => [
                    h(AppVariations, {
                        variations: [
                            {
                                id: 1,
                                name: 'Délka',
                                values: [
                                    { suffix: '-0', label: '15 minut' },
                                    { suffix: '-1', label: '10 minut' },
                                ],
                            },
                            {
                                id: 2,
                                name: 'Miny',
                                values: [
                                    { suffix: '-0', label: 'Ne' },
                                    { suffix: '-1', label: 'Ano' },
                                ],
                            },
                        ],
                        chosen: chosen.value,
                        open: open.value,
                        'onUpdate:open': (v: boolean) => (open.value = v),
                        onSetVariation: (id: number, suffix: string) => (chosen.value = { ...chosen.value, [id]: suffix }),
                    }),
                    h(AppGatesButtons),
                ],
                vestsBar: () => [
                    h(AppTableSelect, {
                        tables: [{ id: 1, name: 'Stůl 1', groupId: null }],
                        modelValue: table.value,
                        'onUpdate:modelValue': (v: number | null) => (table.value = v),
                    }),
                    h(AppGroupSelect, {
                        groups: [{ id: 4, name: 'Skupina 14:00' }],
                        modelValue: group.value,
                        'onUpdate:modelValue': (v: GroupChoice) => (group.value = v),
                    }),
                    h(AppMaxSkill, { modelValue: max.value, 'onUpdate:modelValue': (v: 3 | 6) => (max.value = v) }),
                    h(AppClearAll, { onClear: () => (players.value = {}) }),
                ],
                vests: () =>
                    h(AppVestList, {
                        vests,
                        players: players.value,
                        teams,
                        maxSkill: max.value,
                        packsUrl: '#packs',
                        onSearch: (num: number) => {
                            searching.value = num;
                            query.value = players.value[num]?.name ?? '';
                        },
                        onUpdate: set,
                        onClearPlayer: (num: number) => set(num, entry()),
                        onSwap: (from: number, to: number) => {
                            const a = players.value[from] ?? entry();
                            players.value = { ...players.value, [from]: players.value[to] ?? entry(), [to]: a };
                        },
                    }),
                random: () =>
                    h(AppRandomTeams, {
                        teams,
                        selected: random.value,
                        'onUpdate:selected': (v: TeamKey[]) => (random.value = v),
                    }),
                teams: () =>
                    h(AppTeamNames, {
                        teams: counted.value,
                        onSetTeamName: (key: number, name: string) => (teamName.value = { ...teamName.value, [key]: name }),
                    }),
            });

        const overlays = () => [
            h(AppHelpButton, { onOpen: () => (help.value = true) }),
            h(AppHelpDrawer, { open: help.value, 'onUpdate:open': (v: boolean) => (help.value = v) }),
            h(
                AppGameDrawers,
                { drawers: ['prepared', 'groups', 'tables'], open: drawer.value, 'onUpdate:open': (v: DrawerId | null) => (drawer.value = v) },
                {
                    prepared: () => h(AppPreparedGames, { games: prepared, teams, onLoad: () => (drawer.value = null) }),
                    groups: () => h(AppGroups, { groups, vests: vests.length, teams, onDetail: (id: number) => (detail.value = String(id)) }),
                    tables: () => h(AppTablePlan, { tables, selected: table.value, onSelect: (id: number) => (table.value = id) }),
                },
            ),
            h(AppGroupDetail, {
                open: detail.value !== null,
                'onUpdate:open': (v: boolean) => !v && (detail.value = null),
                name: groups.find((g) => String(g.id) === detail.value)?.name ?? '',
                players: payments.value,
                priceGroups,
                allPriceGroups,
                onPaid: (keys: string[]) => (payments.value = markPaid(payments.value, keys)),
                onCancelPaid: (keys: string[]) => (payments.value = cancelPaid(payments.value, keys)),
                onSetPriceGroup: (keys: string[], id: number) => (payments.value = setPriceGroup(payments.value, keys, id)),
            }),
            h(AppUserSearch, {
                open: searching.value !== null,
                'onUpdate:open': (v: boolean) => !v && (searching.value = null),
                query: query.value,
                'onUpdate:query': (v: string) => (query.value = v),
                results: query.value ? searchResults : [],
                loading: false,
                onPick: (result: { nickname: string }) =>
                    searching.value !== null && set(searching.value, { name: result.nickname, registered: true }),
            }),
            h(AppMusicModes, {
                open: overview.value,
                'onUpdate:open': (v: boolean) => (overview.value = v),
                cards: cards.filter((card) => card.name !== 'Missing art'),
            }),
            h(AppDownloadDialog, { open: false }),
            h(AppLivePanel, {
                agentState: 'online',
                agentName: 'lac-simulator dev (simulated games, no arena)',
                snapshot: props.playing ? live : null,
                teams,
            }),
        ];

        return () =>
            props.shell
                ? h('div', [
                      h(
                          AppNavBar,
                          { brand: 'LaserArenaControl', items: [{ label: 'Nová hra', href: '#', icon: 'plus', current: true }] },
                          {
                              actions: () => [
                                  h(AppGameTimer, { seconds: props.playing ? 597 : 0 }),
                                  h(AppThemeSwitch, {
                                      theme: theme.value,
                                      onChange: (next: 'light' | 'dark') => {
                                          theme.value = next;
                                          document.documentElement.dataset.theme = next;
                                      },
                                  }),
                              ],
                          },
                      ),
                      h('main', { class: 'staff-layout__main' }, [
                          props.notice && !dismissed.value
                              ? h(AppPackNotice, {
                                    items: [
                                        {
                                            severity: 'bad',
                                            text: 'Vesta 6 neposlala výsledky.',
                                            hint: 'Výsledky z této hry jsou ztracené. Před další hrou ji nabijte.',
                                        },
                                        {
                                            severity: 'check',
                                            text: 'Vesta 4 se během hry vypnula (1×).',
                                            hint: 'Zkontrolujte kontakty baterie, kabel a napájecí sadu.',
                                        },
                                    ],
                                    overviewUrl: '#packs',
                                    onDismiss: () => (dismissed.value = true),
                                })
                              : null,
                          form(),
                          // In the page's content, as the page has them.
                          ...overlays(),
                      ]),
                      h('footer', { class: 'staff-layout__footer' }, 'Laser Arena Control next-0123abc (0123abcd)'),
                  ])
                : h('div', [form(), h(AppHelpButton)]);
    },
});
