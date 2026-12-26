import type { GroupSelection, PlayerEntry, SkillLevel, TeamDef, TeamKey } from '@/design-system';
import {
    computed,
    reactive,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type ShallowRef,
    type WritableComputedRef,
} from 'vue';
import { buildExport, buildLoadBody, type FormSnapshot } from './export';
import { groupGame } from './groupGame';
import { asSkill, blankPlayer, isActive, isAnotherName, isBirthday, starScale } from './players';
import type {
    FormCatalog,
    FormPlayer,
    FormProblems,
    GameExport,
    GameImport,
    GameMode,
    GroupChoice,
    GroupOption,
    LoadBody,
    MaxSkill,
    PlayerRecord,
    TeamNameProblem,
} from './types';
import { useModeVariationMemory, type ModeVariationMemory } from './useModeVariationMemory';
import { useMusicChoice, type MusicChoice } from './useMusicChoice';
import { usePlayerLinks, type PlayerLink } from './usePlayerLinks';
import { teamNameProblem, validateForm } from './validation';

/** A team with players, as the list of teams shows it. */
export interface FormTeam extends Pick<TeamDef, 'key' | 'color' | 'textColor'> {
    count: number;
    name: string;
    error: TeamNameProblem | undefined;
}

export interface GameForm {
    /** The rows by vest number; change them only through the functions below. */
    readonly players: Readonly<Record<number, Readonly<FormPlayer>>>;
    /** The vest numbers in the order of the rows. */
    order: ComputedRef<number[]>;
    /** The vests with a named player. */
    activeVests: ComputedRef<number[]>;
    /**
     * The rows as `AppPlayerRow` takes them. `team` is the colour the row shows: in a solo mode the one a named player
     * is loaded with, none while random teams are hidden.
     */
    entries: ComputedRef<Record<number, PlayerEntry>>;
    links: ComputedRef<Record<number, PlayerLink>>;
    music: MusicChoice;

    mode: ComputedRef<GameMode>;
    modeId: WritableComputedRef<number>;
    /** The chosen suffix of each variation of the mode. */
    variations: ComputedRef<Record<string, string>>;
    /** The mode's team colours, in the order of the colours. */
    allowedTeams: ComputedRef<TeamKey[]>;
    /** The team parts of the page are shown. */
    showTeams: ComputedRef<boolean>;
    showVip: ComputedRef<boolean>;
    /** The teams with players, in the order of the colours; none while the teams are not shown. */
    teams: ComputedRef<FormTeam[]>;

    hiddenTeams: WritableComputedRef<boolean>;
    hideResults: WritableComputedRef<boolean>;
    maxSkill: WritableComputedRef<MaxSkill>;
    group: WritableComputedRef<GroupChoice>;
    /** The name of the new group a game brought (`group` is `new-custom`). */
    customGroupName: ComputedRef<string>;
    /** The arena's groups, and those a game brought that are no longer listed. */
    groupOptions: ComputedRef<GroupOption[]>;
    /** Choosing an occupied table chooses its group. */
    tableId: WritableComputedRef<number | null>;

    /** What the last validation or random split refused or warns of; any change of the form clears it. */
    problems: Readonly<ShallowRef<FormProblems>>;

    /** A change of a row's control: the `update` of `AppPlayerRow`. */
    update(vest: number, patch: Partial<PlayerEntry>): void;
    /** The name as typed: the row is no registered player any more. */
    setName(vest: number, name: string): void;
    /** A click on a team: this row only. */
    setTeam(vest: number, team: TeamKey | null): void;
    /** The team from the keyboard or a random split: everybody linked with the row. */
    assignTeam(vest: number, team: TeamKey | null): void;
    /** ↑ and ↓ in a name: the stars of everybody linked with the row, wrapping at the maximum. */
    stepSkill(vest: number, step: 1 | -1): void;
    pickPlayer(vest: number, record: PlayerRecord): void;
    clearPlayer(vest: number): void;
    /** A row dragged onto another: the players trade their vests. */
    swap(a: number, b: number): void;
    clearAll(): void;
    shuffleMode(): void;
    setVariation(variationId: number, suffix: string): void;
    setTeamName(team: TeamKey, name: string): void;
    report(problems: Partial<FormProblems> | null): void;
    /** The server made the group of a `new-custom` load: it is the chosen group from now on. */
    groupCreated(id: number, name: string): void;
    /**
     * @param skills Whether the players' `skill` is stars (the saved form, prepared games) or a rating (finished
     *     games, groups), which is scaled onto the stars.
     */
    import(data: GameImport, skills: 'stars' | 'rating', ours?: (table: number, group: number) => boolean): void;
    /** A group's ticked players on the vests; false, and nothing changes, with nobody ticked. */
    loadGroup(group: GroupSelection): boolean;
    /** The checks before the form goes to the vests (Load, Start from standby); what failed is in `problems`. */
    validate(): boolean;
    toExport(): GameExport;
    toLoadBody(action: LoadBody['action']): LoadBody;
    /** Everything the export consists of, for a deep watch. */
    watched(): unknown[];
}

const noProblems = (): FormProblems => ({ rows: null, missingTeam: [], colours: false, table: null });

/** The colour `LasermaxxGameLoader` loads the players of a solo mode into. */
const SOLO_BLUE: TeamKey = 2;

/**
 * The state of the new game form and everything that can be done with it.
 *
 * @param catalog What the page offers; its lists may change while the page is open.
 */
export function useGameForm(catalog: MaybeRefOrGetter<FormCatalog>, storage: Pick<Storage, 'getItem' | 'setItem'> = localStorage): GameForm {
    const offer = () => toValue(catalog);
    const firstMode = offer().modes[0]!;
    const state = reactive({
        players: {} as Record<number, FormPlayer>,
        teamNames: {} as Record<number, string>,
        modeId: firstMode.id,
        hiddenTeams: false,
        hideResults: false,
        maxSkill: 3 as MaxSkill,
        group: null as GroupChoice,
        customGroupName: '',
        addedGroups: [] as GroupOption[],
        tableId: null as number | null,
    });
    const { players } = state;
    const problems = shallowRef<FormProblems>(noProblems());
    const changed = () => (problems.value = noProblems());
    // One object per row, new only when that row changes: a key typed in one row redraws no other.
    const rows = new Map<number, ComputedRef<PlayerEntry>>();

    const order = computed(() => offer().vests.map((vest) => vest.num));
    const teamKeys = computed(() => offer().teams.map((team) => team.key));
    const music = useMusicChoice(
        () => offer().music,
        () => offer().playlists,
        storage,
    );
    const memory: ModeVariationMemory = useModeVariationMemory(storage);
    const { links, groupOf } = usePlayerLinks(players, order);

    const findMode = (id: number) => offer().modes.find((mode) => mode.id === id);
    const mode = computed(() => findMode(state.modeId) ?? offer().modes[0]!);

    const allowedTeams = computed(() => teamKeys.value.filter((key) => mode.value.teams.includes(key)));
    /**
     * The colour a solo mode loads every player with: the one its load rule forces, else blue when the mode allows it,
     * else its first colour. None for a mode with teams, "Barvičky" among them.
     */
    const soloColour = computed(() => {
        const { type, script, loadTeam } = mode.value;
        if (type !== 'SOLO' || script === 'barvicky') return null;
        return loadTeam ?? (allowedTeams.value.includes(SOLO_BLUE) ? SOLO_BLUE : (allowedTeams.value[0] ?? null));
    });

    const activeVests = computed(() => order.value.filter((vest) => isActive(players[vest]!)));
    const teamCounts = computed(() => {
        const counts: Record<number, number> = {};
        for (const key of teamKeys.value) counts[key] = 0;
        for (const vest of order.value) {
            const team = players[vest]!.team;
            if (team !== null) counts[team]!++;
        }
        return counts;
    });
    const showTeams = computed(() => (mode.value.type === 'TEAM' || mode.value.script === 'barvicky') && !state.hiddenTeams);
    const groupOptions = computed(() => {
        const listed = offer().groups ?? [];
        return [...listed, ...state.addedGroups.filter((added) => !listed.some((group) => group.id === added.id))];
    });
    const table = () => offer().tables?.find((item) => item.id === state.tableId) ?? null;

    /** A mode of one colour gives it to every named player and to nobody else. */
    function normalize(vest: number): void {
        const allowed = allowedTeams.value;
        const player = players[vest]!;
        if (allowed.length === 1) player.team = isActive(player) ? allowed[0]! : null;
    }

    function setName(vest: number, name: string): void {
        const player = players[vest]!;
        if (name === player.name) return;
        const another = isAnotherName(player.name, name);
        player.name = name;
        player.code = '';
        // A mark set by hand stays while the same name is typed on.
        if (player.birthdayOfRecord || another) {
            player.birthday = false;
            player.birthdayOfRecord = false;
        }
        player.realSkill = player.skill;
        normalize(vest);
        changed();
    }

    function putTeam(vests: readonly number[], team: TeamKey | null): void {
        if (team !== null && !allowedTeams.value.includes(team)) return;
        for (const vest of vests) players[vest]!.team = team;
        for (const vest of vests) normalize(vest);
        changed();
    }

    function putSkill(vests: readonly number[], skill: SkillLevel): void {
        for (const vest of vests) {
            const player = players[vest]!;
            player.skill = player.realSkill = skill;
            player.handSkill = true;
        }
        changed();
    }

    function setFlags(vest: number, { vip, birthday }: Partial<PlayerEntry>): void {
        const player = players[vest]!;
        if (vip !== undefined) player.vip = vip;
        if (birthday !== undefined) {
            player.birthday = birthday;
            player.birthdayOfRecord = false;
        }
        changed();
    }

    function update(vest: number, patch: Partial<PlayerEntry>): void {
        if (patch.name !== undefined) setName(vest, patch.name);
        if (patch.team !== undefined) putTeam([vest], patch.team);
        if (patch.skill !== undefined) putSkill([vest], patch.skill);
        if (patch.vip !== undefined || patch.birthday !== undefined) setFlags(vest, patch);
    }

    /** New stars from the ratings, on the scale of everybody named; linked rows get the same. */
    function rescale(eligible: (player: FormPlayer) => boolean = () => true): void {
        const active = activeVests.value;
        const scale = starScale(
            active.map((vest) => players[vest]!.realSkill),
            state.maxSkill,
        );
        const done = new Set<number>();
        for (const vest of active) {
            if (done.has(vest) || !eligible(players[vest]!)) continue;
            const skill = scale(players[vest]!.realSkill);
            for (const linked of groupOf(vest)) {
                if (!eligible(players[linked]!)) continue;
                players[linked]!.skill = skill;
                done.add(linked);
            }
        }
    }

    function pickPlayer(vest: number, record: PlayerRecord): void {
        const player = players[vest]!;
        const replaced = player.code !== '' && player.code !== record.code;
        player.name = record.nickname;
        player.code = record.code;
        player.realSkill = record.rank;
        player.handSkill = false;
        if (record.birthday) {
            player.birthday = isBirthday(record.birthday);
            player.birthdayOfRecord = player.birthday;
        } else if (player.birthdayOfRecord || replaced) {
            player.birthday = false;
            player.birthdayOfRecord = false;
        }
        normalize(vest);
        // Only registered players have a rating to get stars from.
        rescale((other) => other.code !== '' && !other.handSkill);
        changed();
    }

    function clearPlayer(vest: number): void {
        Object.assign(players[vest]!, blankPlayer());
        changed();
    }

    function swap(a: number, b: number): void {
        if (a === b) return;
        const first = { ...players[a]! };
        Object.assign(players[a]!, players[b]!);
        Object.assign(players[b]!, first);
        changed();
    }

    /** What a mode asks of the form; also after its definition changed under the open page. */
    function applyMode(next: GameMode): void {
        if (next.script !== 'barvicky') state.hiddenTeams = false;
        memory.ensure(next);
        for (const vest of order.value) {
            const player = players[vest]!;
            if (player.team !== null && !allowedTeams.value.includes(player.team)) player.team = null;
            normalize(vest);
        }
    }

    function setMode(id: number): void {
        const next = findMode(id);
        if (!next) return;
        state.modeId = id;
        state.hiddenTeams = false;
        applyMode(next);
        changed();
    }

    function clearAll(): void {
        for (const vest of order.value) Object.assign(players[vest]!, blankPlayer());
        for (const team of offer().teams) state.teamNames[team.key] = team.defaultName;
        state.hideResults = false;
        state.group = null;
        state.customGroupName = '';
        state.tableId = null;
        setMode(offer().modes[0]!.id);
    }

    function selectTable(id: number | null): void {
        state.tableId = id;
        const groupId = table()?.groupId;
        if (groupId && offer().groups) state.group = groupOptions.value.some((group) => group.id === groupId) ? groupId : null;
        changed();
    }

    function addGroup(id: number, name: string): void {
        if (!groupOptions.value.some((group) => group.id === id)) state.addedGroups.push({ id, name });
    }

    function importGroup(group: GameImport['group']): void {
        if (!group?.id) return;
        if (group.id === -1) {
            state.group = 'new-custom';
            state.customGroupName = group.name;
            return;
        }
        addGroup(group.id, group.name);
        state.group = group.id;
    }

    function importPlayers(data: GameImport, skills: 'stars' | 'rating'): void {
        if (!((data.playerCount ?? 0) > 0)) return;
        const imported = Object.values(data.players ?? {});
        const ratings = skills === 'rating' ? imported.map((player) => player.avgSkill || player.skill!) : [];
        const scale = starScale(ratings, state.maxSkill);
        for (const entry of imported) {
            const vest = Number(entry.vest);
            const player = players[vest];
            if (!player) continue;
            player.name = entry.name;
            if (typeof entry.color === 'number' && allowedTeams.value.includes(entry.color as TeamKey)) player.team = entry.color as TeamKey;
            normalize(vest);
            if (skills === 'rating') {
                // Linked rows are one person: the last of them decides, as on the old page.
                const skill = scale(entry.skill!);
                for (const linked of groupOf(vest)) players[linked]!.skill = skill;
                player.realSkill = entry.skill!;
                player.handSkill = false;
            } else {
                // Saved stars are each row's own. A saved rating is what a registered player's stars are scaled from.
                player.skill = asSkill(entry.skill);
                player.realSkill = entry.rating ?? player.skill;
                player.handSkill = (entry.rating ?? null) === null;
            }
            if (entry.vip) player.vip = true;
            if (entry.birthday) {
                player.birthday = true;
                // A mark saved with a registered player came with that player.
                player.birthdayOfRecord = skills === 'rating' || Boolean(entry.code);
            }
            if (entry.code) player.code = entry.code;
        }
        for (const team of Object.values(data.teams ?? {})) {
            if (typeof team.color === 'number' && team.color in state.teamNames) state.teamNames[team.color] = team.name;
        }
        // Stars over three need the longer scale.
        if (skills === 'rating' ? Math.max(3, ...ratings) > 3 : imported.some((player) => asSkill(player.skill) > 3)) {
            state.maxSkill = 6;
            if (skills === 'rating') rescale();
        }
    }

    function importGame(data: GameImport, skills: 'stars' | 'rating', ours?: (table: number, group: number) => boolean): void {
        clearAll();
        const sent = data.mode;
        const known = sent?.id ? findMode(sent.id) : offer().modes.find((item) => item.name === sent?.name);
        // The mode first: its colours decide which teams the players keep.
        if (known) {
            memory.replace(known.id, sent!.variations);
            setMode(known.id);
        }
        if (data.hiddenTeams && mode.value.script === 'barvicky') state.hiddenTeams = true;
        importPlayers(data, skills);
        if (data.music?.id) music.choose(data.music.id);
        state.hideResults = data.hideResults ?? false;
        if (data.playlist) music.choosePlaylist(data.playlist);
        if (offer().groups) importGroup(data.group);
        const seat = offer().tables?.find((item) => item.id === data.table?.id);
        // LAC gives a game without a group the group sitting at its table: only a free table or its own is taken.
        const occupied = seat !== undefined && seat.groupId !== null && seat.groupId !== state.group && !ours?.(seat.id, seat.groupId);
        state.tableId = seat && !occupied ? seat.id : null;
        if (occupied) problems.value = { ...noProblems(), table: 'occupied' };
    }

    function loadGroup(group: GroupSelection): boolean {
        const data = groupGame(group, order.value, { id: mode.value.id, variations: memory.chosen(mode.value) });
        if (!data) return false;
        importGame(data, 'rating');
        const seat = offer().tables?.find((item) => item.groupId === group.id);
        if (seat) selectTable(seat.id);
        return true;
    }

    function validate(): boolean {
        const result = validateForm({
            players,
            order: order.value,
            teams: mode.value.type === 'TEAM' && !state.hiddenTeams,
            teamNames: state.teamNames,
        });
        problems.value = result.problems;
        return result.ok;
    }

    function snapshot(): FormSnapshot {
        const choice = offer().groups ? state.group : null;
        return {
            players,
            order: order.value,
            mode: mode.value,
            teamKeys: teamKeys.value,
            teamNames: state.teamNames,
            teamCounts: teamCounts.value,
            group:
                choice === null
                    ? null
                    : {
                          choice,
                          name:
                              typeof choice === 'number'
                                  ? (groupOptions.value.find((group) => group.id === choice)?.name ?? '')
                                  : state.customGroupName,
                      },
            hideResults: state.hideResults,
            hiddenTeams: mode.value.script === 'barvicky' && state.hiddenTeams,
        };
    }

    function row(vest: number): PlayerEntry {
        let entry = rows.get(vest);
        if (!entry) {
            entry = computed(() => {
                // A removed vest's row is asked once more before the list of rows is made again.
                const player = players[vest] ?? blankPlayer();
                const { name, skill, vip, birthday, code } = player;
                // While teams are not shown, a row has only the colour a solo mode gives its named player.
                const team = showTeams.value ? player.team : isActive(player) ? soloColour.value : null;
                return { name, team, skill, vip, birthday, registered: code !== '' };
            });
            rows.set(vest, entry);
        }
        return entry.value;
    }

    // What the page offers can change while it is open (a vest added, a mode switched off). One rule for all of it:
    // what is no longer offered goes back to what a fresh form has, cleaned up as a choice by hand is.
    let listedGroups: number[] = [];
    function follow(): void {
        const { vests, teams, modes, tables, groups } = offer();
        for (const vest of Object.keys(players).map(Number)) {
            if (vests.some((item) => item.num === vest)) continue;
            delete players[vest];
            rows.delete(vest);
        }
        for (const { num } of vests) players[num] ??= blankPlayer();
        for (const team of teams) state.teamNames[team.key] ??= team.defaultName;
        for (const key of Object.keys(state.teamNames).map(Number)) {
            if (!teams.some((team) => team.key === key)) delete state.teamNames[key];
        }
        const current = findMode(state.modeId);
        if (current) applyMode(current);
        else setMode(modes[0]!.id);
        if (!tables?.some((item) => item.id === state.tableId)) state.tableId = null;
        // Only a listed group can disappear: one a game brought was never listed and stays.
        const listed = groups?.map((group) => group.id) ?? [];
        const gone = listedGroups.filter((id) => !listed.includes(id));
        listedGroups = listed;
        state.addedGroups = state.addedGroups.filter((group) => !gone.includes(group.id));
        if (typeof state.group === 'number' && gone.includes(state.group)) state.group = null;
        music.follow();
    }
    watch(offer, follow, { deep: true, immediate: true, flush: 'sync' });

    return {
        players,
        order,
        activeVests,
        entries: computed(() => Object.fromEntries(order.value.map((vest) => [vest, row(vest)]))),
        links,
        music,
        mode,
        modeId: computed({ get: () => state.modeId, set: setMode }),
        variations: computed(() => memory.chosen(mode.value)),
        allowedTeams,
        showTeams,
        showVip: computed(() => mode.value.script !== 'gladiator'),
        teams: computed(() => {
            if (!showTeams.value) return [];
            return offer()
                .teams.filter((team) => teamCounts.value[team.key]! > 0)
                .map(({ key, color, textColor }) => ({
                    key,
                    color,
                    textColor,
                    count: teamCounts.value[key]!,
                    name: state.teamNames[key]!,
                    error: teamNameProblem(state.teamNames[key]!),
                }));
        }),
        hiddenTeams: computed({
            get: () => state.hiddenTeams,
            set: (value: boolean) => {
                state.hiddenTeams = value;
                changed();
            },
        }),
        hideResults: computed({
            get: () => state.hideResults,
            set: (value: boolean) => {
                state.hideResults = value;
                changed();
            },
        }),
        maxSkill: computed({
            get: () => state.maxSkill,
            set: (max: MaxSkill) => {
                if (max === state.maxSkill) return;
                state.maxSkill = max;
                rescale();
                changed();
            },
        }),
        group: computed({
            get: () => state.group,
            set: (group: GroupChoice) => {
                state.group = group;
                changed();
            },
        }),
        customGroupName: computed(() => state.customGroupName),
        groupOptions,
        tableId: computed({ get: () => state.tableId, set: selectTable }),
        problems,
        update,
        setName,
        setTeam: (vest, team) => putTeam([vest], team),
        assignTeam: (vest, team) => putTeam(groupOf(vest), team),
        stepSkill(vest, step) {
            const { skill } = players[vest]!;
            const max = state.maxSkill;
            const next = step === 1 ? (skill >= max ? 1 : skill + 1) : skill <= 1 ? max : skill - 1;
            putSkill(groupOf(vest), next as SkillLevel);
        },
        pickPlayer,
        clearPlayer,
        swap,
        clearAll,
        shuffleMode() {
            const { modes } = offer();
            setMode(modes[Math.floor(Math.random() * modes.length)]!.id);
        },
        setVariation(variationId, suffix) {
            memory.set(state.modeId, variationId, suffix);
            changed();
        },
        setTeamName(team, name) {
            state.teamNames[team] = name;
            changed();
        },
        report(reported) {
            problems.value = { ...noProblems(), ...reported };
        },
        groupCreated(id, name) {
            addGroup(id, name);
            state.group = id;
        },
        import: importGame,
        loadGroup,
        validate,
        toExport: () =>
            buildExport(snapshot(), {
                links: links.value,
                variations: memory.valuesFor(state.modeId),
                musicId: music.pickId(),
                playlistId: music.state.playlistId,
                table: offer().tables ? table() : null,
            }),
        toLoadBody: (action) =>
            buildLoadBody(action, snapshot(), {
                variations: memory.chosen(mode.value),
                hiddenTeams: state.hiddenTeams,
                usePlaylist: music.state.usePlaylist,
                playlistId: music.state.playlistId,
                music: music.state.value,
                groupSelect: offer().groups ? state.group : undefined,
                tableSelect: offer().tables ? state.tableId : undefined,
                maxSkill: state.maxSkill,
            }),
        watched: () => [state, music.state, memory.memory],
    };
}
