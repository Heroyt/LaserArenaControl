/** The whole new game page from its components, filled with test data, at the width it is given. */
import { computed, defineComponent, h, ref } from 'vue';
import AppClearAll from '../ui/AppClearAll/AppClearAll.vue';
import AppGameControls from '../ui/AppGameControls/AppGameControls.vue';
import AppGatesButtons from '../ui/AppGatesButtons/AppGatesButtons.vue';
import AppGroupSelect from '../ui/AppGroupSelect/AppGroupSelect.vue';
import AppHelpButton from '../ui/AppHelpButton/AppHelpButton.vue';
import AppHideResults from '../ui/AppHideResults/AppHideResults.vue';
import AppLastGames from '../ui/AppLastGames/AppLastGames.vue';
import AppMaxSkill from '../ui/AppMaxSkill/AppMaxSkill.vue';
import AppModeSelect from '../ui/AppModeSelect/AppModeSelect.vue';
import AppMusicSelect from '../ui/AppMusicSelect/AppMusicSelect.vue';
import AppNewGameLayout from '../ui/AppNewGameLayout/AppNewGameLayout.vue';
import AppPrintControls from '../ui/AppPrintControls/AppPrintControls.vue';
import AppRandomTeams from '../ui/AppRandomTeams/AppRandomTeams.vue';
import AppSystemSelect from '../ui/AppSystemSelect/AppSystemSelect.vue';
import AppTableSelect from '../ui/AppTableSelect/AppTableSelect.vue';
import AppTeamNames from '../ui/AppTeamNames/AppTeamNames.vue';
import AppVariations from '../ui/AppVariations/AppVariations.vue';
import AppVestList from '../ui/AppVestList/AppVestList.vue';
import type { GroupChoice, PlayerEntry, TeamKey } from '../ui/gameTypes';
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
    setup() {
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

        return () =>
            h('div', [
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
                    controls: () => h(AppGameControls, { status: 'STANDBY' }),
                    games: () => h(AppLastGames, { games: [] }),
                    print: () => h(AppPrintControls, { actions: ['Testovací obrazovka'] }),
                    mode: () =>
                        h(AppModeSelect, {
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
                }),
                h(AppHelpButton),
            ]);
    },
});
