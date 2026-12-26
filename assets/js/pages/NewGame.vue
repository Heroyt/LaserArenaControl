<script setup lang="ts">
import { useBusy, type BusyKind } from '@/composables/useBusy';
import { useConsoleControl } from '@/composables/useConsoleControl';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import {
    AppBusy,
    AppDownloadDialog,
    AppGameDrawers,
    AppGroupDetail,
    AppGroups,
    AppHelpButton,
    AppHelpDrawer,
    AppLivePanel,
    AppMusicModes,
    AppPackNotice,
    AppPreparedGames,
    AppTablePlan,
    AppUserSearch,
    failedPart,
    prefetchParts,
    type DrawerId,
    type GroupSelection,
    type LazyPart,
    type SearchResult,
} from '@/design-system';
import type { FormCatalog, GameImport } from '@/game-form/types';
import { useGameForm } from '@/game-form/useGameForm';
import { useGameLoad } from '@/game-form/useGameLoad';
import { useRandomTeams } from '@/game-form/useRandomTeams';
import { useSavedForm } from '@/game-form/useSavedForm';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { useGameGroups } from '@/new-game/groups/useGameGroups';
import { useGroupDetail } from '@/new-game/groups/useGroupDetail';
import { useTables } from '@/new-game/groups/useTables';
import NewGameBoard from '@/new-game/NewGameBoard.vue';
import type { NewGameProps } from '@/new-game/types';
import { useKeyboard } from '@/new-game/useKeyboard';
import { useLastGames } from '@/new-game/useLastGames';
import { useLivePanel } from '@/new-game/useLivePanel';
import { usePackSigns } from '@/new-game/usePackSigns';
import { usePlayerSearch } from '@/new-game/usePlayerSearch';
import { usePreparedGames } from '@/new-game/usePreparedGames';
import { useResultBoard } from '@/new-game/useResultBoard';
import { useVestStatus } from '@/new-game/useVestStatus';
import type { ShellProps } from '@/payload/types';
import { Head, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref, shallowRef, useTemplateRef, watch, type Ref } from 'vue';

/** "New game" (/): the arena's staff put the players on the vests and run the console. */
const props = defineProps<NewGameProps>();

const shell = usePage().props.shell as ShellProps;
const notifications = useNotifications();

// Today's groups and tables: a rework on new data follows, so their wiring stays in `new-game/groups/`.
const groups = useGameGroups(props.groups, shell.eventsUrl);
const tables = useTables(props.tables, shell.eventsUrl);
const catalog = computed<FormCatalog>(() => ({
    vests: props.vests,
    teams: props.teams,
    modes: props.modes,
    music: props.music,
    playlists: props.playlists,
    groups: groups.options.value,
    tables: tables.list.value,
}));
const form = useGameForm(catalog);
const random = useRandomTeams(form);
const saved = useSavedForm(form);
saved.restore(props.game);
watch(tables.list, () => saved.seen(tables.groupAt), { immediate: true });

const drawer = shallowRef<DrawerId | null>(null);
const prepared = usePreparedGames(
    props.system,
    computed(() => drawer.value === 'prepared'),
);

const control = props.features.control ? useConsoleControl(props.system, shell.eventsUrl) : null;
const status = computed(() => control?.status.value ?? null);
const loader = useGameLoad({
    systemId: props.system,
    form,
    control,
    saved,
    keepLoaded: props.features.preparedGames,
    onKept: () => void prepared.refresh(),
});
watch(loader.failure, (failure) => {
    if (failure === 'mode-without-load-name') notifications.notify({ type: 'danger', content: langText('setup.error.noLoadName') });
});
/** The warning of the last import that left its table out. */
let takenNotice: number | undefined;
watch(
    // The whole object: two imports in a row may both find their table taken.
    () => form.problems.value,
    (problems) => {
        takenNotice = problems.table ? notifications.notify({ type: 'warning', content: langText('setup.table.taken') }) : undefined;
    },
    // A `?game=` or saved form may have been put in before this watched.
    { immediate: true },
);

/** The console command being sent: its button shows it, and the others wait. */
const command = shallowRef<'load' | 'start' | 'stop'>();
async function run(name: 'load' | 'start' | 'stop', task: () => Promise<unknown>): Promise<void> {
    if (command.value) return;
    command.value = name;
    try {
        await task();
    } finally {
        command.value = undefined;
    }
}
const load = () => run('load', () => loader.load());
const start = () => run('start', () => loader.start());
const stop = () => run('stop', async () => control?.stop());

const downloadCommand = shallowRef<'retry' | 'cancel' | null>(null);
async function download(name: 'retry' | 'cancel'): Promise<void> {
    if (!control || downloadCommand.value) return;
    downloadCommand.value = name;
    try {
        await (name === 'retry' ? control.retryDownload() : control.cancelDownload());
    } finally {
        downloadCommand.value = null;
    }
}

/** LAC still takes a finished game for running until its results are in: the idle screen keeps away meanwhile. */
const idleCovered = computed(() => status.value === 'STANDBY' || status.value === 'DOWNLOAD' || status.value === 'DOWNLOADING');

const lastGames = useLastGames(shell.eventsUrl, () => new Map(props.modes.map((mode) => [mode.id, mode.label])));
const lastGame = ref('');
let brought = 0;
/**
 * A game is put into the form at once, so that whatever the operator chooses or types next stays. Who sits at its table
 * is read after that: the game never keeps a table that others have sat down at meanwhile.
 */
async function bring(game: GameImport, skills: 'stars' | 'rating'): Promise<void> {
    const latest = ++brought;
    form.import(game, skills);
    // The import refuses a table by the list as it is, which may be old: the game's table gets a second look.
    const chosen = form.tableId.value;
    const table = chosen ?? game.table?.id;
    const group = form.group.value;
    const read = await tables.refresh();
    if (table === undefined || latest !== brought || form.tableId.value !== chosen || form.group.value !== group) return;
    const sitting = tables.groupAt(table);
    if (read && (sitting === null || sitting === group)) {
        if (chosen !== null || !tables.list.value?.some((item) => item.id === table)) return;
        form.tableId.value = table;
        if (takenNotice !== undefined) notifications.dismiss(takenNotice);
    } else if (chosen !== null) {
        // Without a fresh read nobody can tell who sits there; the failed read has said why.
        form.tableId.value = null;
        if (read) notifications.notify({ type: 'warning', content: langText('setup.table.taken') });
    }
}
async function selectLastGame(code: string): Promise<void> {
    const game = lastGames.find(code);
    if (!game) return;
    lastGame.value = code;
    await bring(game, 'rating');
}
async function loadPrepared(id: number): Promise<void> {
    const game = prepared.data(id);
    if (!game) return;
    drawer.value = null;
    lastGame.value = '';
    await bring(game, 'stars');
}

/** A table chosen by hand chooses its group: by what is known at once, and again by what the server says. */
async function chooseTable(id: number | null): Promise<void> {
    const before = tables.groupAt(id);
    form.tableId.value = id;
    const picked = form.group.value;
    await tables.refresh();
    const now = tables.groupAt(id);
    const unlisted = now !== null && !groups.options.value?.some((group) => group.id === now);
    if (now === before && !unlisted) return;
    if (unlisted) await groups.refresh();
    // A table or a group chosen by hand meanwhile stays.
    if (form.tableId.value !== id || form.group.value !== picked) return;
    if (now !== before && picked === before) form.group.value = null;
    form.tableId.value = id;
}
const groupCards = useTemplateRef<InstanceType<typeof AppGroups>>('groupCards');
const newGroupName = ref('');
async function createGroup(name: string): Promise<void> {
    if (await groups.create(name)) newGroupName.value = '';
}
function loadPlayers(selection: GroupSelection): void {
    if (form.loadGroup(selection)) lastGame.value = '';
}
/** The table's group on the vests, ticked as its card is, and the table itself. */
async function loadTable(id: number): Promise<void> {
    const groupId = tables.groupAt(id);
    if (groupId === null || !(await groups.ensure(groupId))) return;
    // The card of a group just read is drawn now.
    await nextTick();
    const selection = groupCards.value?.selection(groupId);
    if (selection?.players.length) loadPlayers(selection);
    else if (groups.groups.value.find((group) => group.id === groupId)?.players.length) {
        notifications.notify({ type: 'warning', content: langText('drawers.group.pickPlayers') });
    }
    form.tableId.value = id;
}
async function cleanTable(id: number): Promise<void> {
    const groupId = tables.groupAt(id);
    await tables.clean(id);
    if (groupId === null || tables.groupAt(id) === groupId) return;
    groups.forget(groupId);
    if (form.group.value === groupId) form.group.value = null;
    await groups.refresh();
}
// What a drawer lists may have changed on another computer: read it when the drawer opens.
watch(drawer, (opened) => {
    if (opened !== 'groups' && opened !== 'tables') return;
    void groups.refresh();
    void tables.refresh();
});
const drawers = computed<DrawerId[]>(() => {
    const list: DrawerId[] = [];
    if (props.features.preparedGames) list.push('prepared');
    if (props.groups) list.push('groups');
    if (props.groups && props.tables) list.push('tables');
    return list;
});
function clearAll(): void {
    brought++;
    form.clearAll();
    lastGame.value = '';
}

const board = useResultBoard();
const detail = useGroupDetail(() => props.priceGroups, board.print, shell.eventsUrl);

const vestStatus = useVestStatus(() => props.vests);
const packs = props.features.packs ? usePackSigns(props.system, shell.eventsUrl) : null;
const packsUrl = `/settings/packs?system=${props.system}`;
function charged(num: number): void {
    const vest = props.vests.find((item) => item.num === num);
    if (vest) void packs?.charged(vest.id);
}

const search = usePlayerSearch();
function searchFor(vest: number): void {
    search.start(vest, form.players[vest]?.name ?? '');
}
function pickFound(result: SearchResult): void {
    if (search.vest.value !== null) form.pickPlayer(search.vest.value, result);
}

const overview = ref(false);
/** A card of the overview with one mode chooses that mode, one with more its group. */
function pickCard(name: string): void {
    const card = props.musicCards.find((item) => item.name === name);
    if (!card) return;
    if (card.modes.length === 1) form.music.choose(card.modes[0]!.id);
    else form.music.pickGroup(card.group);
}

const live = useLivePanel(props.system, shell.eventsUrl);
/** Folded on every screen, and kept as the operator left it while the page lives. */
const liveFolded = ref(true);

const variationsOpen = ref(false);
const help = ref(false);
// The dialogs come with their first opening; their code is fetched when the page is idle.
const seenOnce = (source: Ref<unknown>) => {
    const seen = ref(false);
    watch(source, (value) => value && (seen.value = true), { immediate: true });
    return seen;
};
const musicSeen = seenOnce(overview);
const searchSeen = seenOnce(search.open);
const detailSeen = seenOnce(detail.open);
const helpSeen = seenOnce(help);
const tablesSeen = seenOnce(computed(() => drawer.value === 'tables'));
// A part whose code did not come (the server away) is closed and forgotten, so that opening it again tries again.
const lazyParts: Record<LazyPart, { seen: Ref<boolean>; close: () => void }> = {
    groupDetail: { seen: detailSeen, close: () => (detail.open.value = false) },
    helpDrawer: { seen: helpSeen, close: () => (help.value = false) },
    musicModes: { seen: musicSeen, close: () => (overview.value = false) },
    tablePlan: { seen: tablesSeen, close: () => (drawer.value = null) },
    userSearch: { seen: searchSeen, close: () => (search.open.value = false) },
};
watch(failedPart, (failed) => {
    const { seen, close } = lazyParts[failed!.part];
    close();
    seen.value = false;
    notifications.notify({ type: 'danger', content: langText('shell.error.network') });
});
onMounted(() => {
    const prefetch = () => {
        void prefetchParts();
        // The overview's pictures, so that its cards do not wait for them.
        for (const card of props.musicCards) for (const url of [card.icon, card.background]) if (url) new Image().src = url;
    };
    if ('requestIdleCallback' in window) requestIdleCallback(prefetch);
    else setTimeout(prefetch, 1500);
});
useKeyboard({
    // As today: Enter starts an armed console and loads a standing one, or one without control or a known state.
    send: () => {
        if (status.value === 'ARMED') void start();
        else if (status.value !== 'PLAYING' && status.value !== 'DOWNLOAD' && status.value !== 'DOWNLOADING') void load();
    },
    clear: clearAll,
    variations: () => form.mode.value.variations.length && (variationsOpen.value = !variationsOpen.value),
    help: () => (help.value = !help.value),
    helpOpen: () => help.value,
});

const busy = useBusy();
function busyState(kind: BusyKind) {
    if (busy.state[kind]) return 'loading';
    const success = busy.state.marks[kind];
    if (success === null) return 'idle';
    return success ? 'success' : 'error';
}
</script>

<template>
    <Head :title="langText('setup.title')" />
    <StaffLayout :idle-covered="idleCovered">
        <h1 class="visually-hidden">{{ langText('setup.title') }}</h1>
        <AppPackNotice v-if="packs?.notice.value" :items="packs.notice.value.items" :overview-url="packsUrl" @dismiss="packs.dismiss()" />
        <NewGameBoard
            v-model:variations-open="variationsOpen"
            :page="props"
            :tables="tables.list.value"
            :form="form"
            :random="random"
            :status="status"
            :command="command"
            :vests="vestStatus.vests.value"
            :packs="packs?.signs.value ?? {}"
            :suggestions="search.suggestions.value"
            :last-games="lastGames.games.value"
            :last-game="lastGame"
            @load="load"
            @start="start"
            @stop="stop"
            @prepare="prepared.prepare(form.toExport())"
            @select-last-game="selectLastGame"
            @clear-all="clearAll"
            @print="board.print"
            @show-last-game="board.showLastGame"
            @gate-event="board.gateEvent"
            @start-gates="board.startGates"
            @stop-gates="board.stopGates"
            @overview="overview = true"
            @search="searchFor"
            @query="search.suggest"
            @pick-player="form.pickPlayer"
            @vest-status="vestStatus.save"
            @charged="charged"
            @choose-table="chooseTable"
        />

        <AppLivePanel
            v-model:folded="liveFolded"
            :agent-state="live.agentState.value"
            :agent-name="live.agentName.value"
            :snapshot="live.snapshot.value"
            :teams="teams"
        />
        <AppUserSearch
            v-if="searchSeen"
            v-model:open="search.open.value"
            :query="search.query.value"
            :results="search.results.value"
            :loading="search.loading.value"
            @update:query="search.type"
            @pick="pickFound"
        />
        <AppMusicModes v-if="musicSeen" v-model:open="overview" :cards="musicCards" @pick-group="pickCard" @pick-mode="form.music.pickMode" />

        <AppGameDrawers v-model:open="drawer" :drawers="drawers" :eager="['groups']">
            <template #prepared>
                <AppPreparedGames
                    :games="prepared.games.value"
                    :teams="teams"
                    @load="loadPrepared"
                    @delete="prepared.remove"
                    @delete-all="prepared.removeAll"
                />
            </template>
            <template #groups>
                <AppGroups
                    ref="groupCards"
                    v-model:new-name="newGroupName"
                    :groups="groups.groups.value"
                    :vests="vestStatus.vests.value.length"
                    :teams="props.teams"
                    @create="createGroup"
                    @rename="groups.rename"
                    @disable="groups.disable"
                    @load-players="loadPlayers"
                    @detail="detail.show"
                />
            </template>
            <template #tables>
                <AppTablePlan
                    v-if="tablesSeen"
                    :tables="tables.list.value ?? []"
                    :selected="form.tableId.value"
                    @select="chooseTable"
                    @load="loadTable"
                    @clean="cleanTable"
                />
            </template>
        </AppGameDrawers>
        <AppGroupDetail
            v-if="props.groups && detailSeen"
            v-model:open="detail.open.value"
            :name="detail.name.value"
            :players="detail.rows.value"
            :price-groups="props.priceGroups"
            :all-price-groups="props.allPriceGroups"
            :printing="detail.printing.value"
            @set-price-group="detail.setPriceGroup"
            @paid="detail.paid"
            @cancel-paid="detail.cancelPaid"
            @print="detail.print"
            @close="detail.close"
        />
        <AppHelpButton @open="help = true" />
        <AppHelpDrawer v-if="helpSeen" v-model:open="help" />
        <AppDownloadDialog
            v-if="control"
            :open="status === 'DOWNLOAD'"
            :busy="downloadCommand"
            @retry="download('retry')"
            @cancel="download('cancel')"
        />
        <AppBusy :state="busyState('full')" />
        <AppBusy :state="busyState('small')" variant="corner" />
    </StaffLayout>
</template>
