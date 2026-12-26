<script setup lang="ts">
import { useBusy, type BusyKind } from '@/composables/useBusy';
import { useConsoleControl } from '@/composables/useConsoleControl';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import {
    AppBusy,
    AppDownloadDialog,
    AppGameDrawers,
    AppHelpButton,
    AppHelpDrawer,
    AppLivePanel,
    AppMusicModes,
    AppPackNotice,
    AppPreparedGames,
    AppUserSearch,
    type DrawerId,
    type SearchResult,
} from '@/design-system';
import type { FormCatalog } from '@/game-form/types';
import { useGameForm } from '@/game-form/useGameForm';
import { useGameLoad } from '@/game-form/useGameLoad';
import { useRandomTeams } from '@/game-form/useRandomTeams';
import { useSavedForm } from '@/game-form/useSavedForm';
import StaffLayout from '@/layouts/StaffLayout.vue';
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
import { computed, ref, shallowRef, watch } from 'vue';

/** "New game" (/): the arena's staff put the players on the vests and run the console. */
const props = defineProps<NewGameProps>();

const shell = usePage().props.shell as ShellProps;
const notifications = useNotifications();

const catalog = computed<FormCatalog>(() => ({
    vests: props.vests,
    teams: props.teams,
    modes: props.modes,
    music: props.music,
    playlists: props.playlists,
    groups: props.groups,
    tables: props.tables,
}));
const form = useGameForm(catalog);
const random = useRandomTeams(form);
const saved = useSavedForm(form);
saved.restore(props.game);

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
watch(
    () => form.problems.value.table,
    (table) => table && notifications.notify({ type: 'warning', content: langText('setup.table.taken') }),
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
function selectLastGame(code: string): void {
    const game = lastGames.find(code);
    if (!game) return;
    form.import(game, 'rating');
    lastGame.value = code;
}
function loadPrepared(id: number): void {
    const game = prepared.data(id);
    if (!game) return;
    form.import(game, 'stars');
    lastGame.value = '';
    drawer.value = null;
}
const drawers = computed<DrawerId[]>(() => (props.features.preparedGames ? ['prepared'] : []));
function clearAll(): void {
    form.clearAll();
    lastGame.value = '';
}

const board = useResultBoard();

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
    if (busy.state.result?.kind !== kind) return 'idle';
    return busy.state.result.success ? 'success' : 'error';
}
</script>

<template>
    <Head :title="shell.appName" />
    <StaffLayout :idle-covered="idleCovered">
        <h1 class="visually-hidden">{{ langText('setup.title') }}</h1>
        <AppPackNotice v-if="packs?.notice.value" :items="packs.notice.value.items" :overview-url="packsUrl" @dismiss="packs.dismiss()" />
        <NewGameBoard
            v-model:variations-open="variationsOpen"
            :page="props"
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
        />

        <AppLivePanel
            v-model:folded="liveFolded"
            :agent-state="live.agentState.value"
            :agent-name="live.agentName.value"
            :snapshot="live.snapshot.value"
            :teams="teams"
        />
        <AppUserSearch
            v-model:open="search.open.value"
            :query="search.query.value"
            :results="search.results.value"
            :loading="search.loading.value"
            @update:query="search.type"
            @pick="pickFound"
        />
        <AppMusicModes v-model:open="overview" :cards="musicCards" @pick-group="pickCard" @pick-mode="form.music.pickMode" />

        <AppGameDrawers v-model:open="drawer" :drawers="drawers">
            <template #prepared>
                <AppPreparedGames
                    :games="prepared.games.value"
                    :teams="teams"
                    @load="loadPrepared"
                    @delete="prepared.remove"
                    @delete-all="prepared.removeAll"
                />
            </template>
        </AppGameDrawers>
        <AppHelpButton @open="help = true" />
        <AppHelpDrawer v-model:open="help" />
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
