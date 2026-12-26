<script setup lang="ts">
import { useBusy, type BusyKind } from '@/composables/useBusy';
import { useConsoleControl } from '@/composables/useConsoleControl';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import { AppBusy, AppDownloadDialog, AppHelpButton, AppHelpDrawer } from '@/design-system';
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
import { useResultBoard } from '@/new-game/useResultBoard';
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

const control = props.features.control ? useConsoleControl(props.system, shell.eventsUrl) : null;
const status = computed(() => control?.status.value ?? null);
const loader = useGameLoad({
    systemId: props.system,
    form,
    control,
    saved,
    keepLoaded: props.features.preparedGames,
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
function clearAll(): void {
    form.clearAll();
    lastGame.value = '';
}

const board = useResultBoard();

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
        <NewGameBoard
            v-model:variations-open="variationsOpen"
            :page="props"
            :form="form"
            :random="random"
            :status="status"
            :command="command"
            :last-games="lastGames.games.value"
            :last-game="lastGame"
            @load="load"
            @start="start"
            @stop="stop"
            @select-last-game="selectLastGame"
            @clear-all="clearAll"
            @print="board.print"
            @show-last-game="board.showLastGame"
            @gate-event="board.gateEvent"
            @start-gates="board.startGates"
            @stop-gates="board.stopGates"
        />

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
