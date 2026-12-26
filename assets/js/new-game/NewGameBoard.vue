<script setup lang="ts">
import { langText } from '@/copy';
import type { ConsoleStatus, LastGame, PackSign, PlayerRecord, TableOption, TeamKey, Vest } from '@/design-system';
import {
    AppClearAll,
    AppCollapse,
    AppGameControls,
    AppGatesButtons,
    AppGroupSelect,
    AppHiddenTeams,
    AppHideResults,
    AppLastGames,
    AppMaxSkill,
    AppModeSelect,
    AppMusicSelect,
    AppNewGameLayout,
    AppPrintControls,
    AppRandomTeams,
    AppSystemSelect,
    AppTableSelect,
    AppTeamNames,
    AppVariations,
    AppVestList,
} from '@/design-system';
import type { GameForm } from '@/game-form/useGameForm';
import type { RandomTeams } from '@/game-form/useRandomTeams';
import { useSystemChoice } from '@/game-form/useSystemChoice';
import type { ArenaVest, NewGameProps } from './types';

/**
 * The form of the new game page in its grid: every control bound to the form, and what needs the server emitted to the
 * page.
 */
const props = defineProps<{
    page: Pick<NewGameProps, 'system' | 'systems' | 'modes' | 'teams' | 'playlists' | 'gateActions' | 'printUrls' | 'features' | 'groups'>;
    /** The tables as last read; null without the feature. */
    tables: readonly TableOption[] | null;
    /** The vests as last marked. */
    vests: ArenaVest[];
    packs: Record<number, PackSign>;
    suggestions: { vest: number; players: PlayerRecord[] } | null;
    form: GameForm;
    random: RandomTeams;
    /** Null without the feature `control` or before the console answers. */
    status: ConsoleStatus | null;
    /** The console command being sent. */
    command?: 'load' | 'start' | 'stop';
    lastGames: LastGame[];
    lastGame: string;
}>();
const variationsOpen = defineModel<boolean>('variationsOpen', { required: true });
const emit = defineEmits<{
    load: [];
    start: [];
    stop: [];
    prepare: [];
    selectLastGame: [code: string];
    clearAll: [];
    print: [url: string];
    showLastGame: [];
    gateEvent: [name: string];
    startGates: [];
    stopGates: [];
    overview: [];
    search: [vest: number];
    query: [vest: number, text: string];
    pickPlayer: [vest: number, record: PlayerRecord];
    vestStatus: [vest: number, value: { status: Vest['status']; info: string }];
    charged: [vest: number];
    chooseTable: [id: number | null];
}>();

// A form and a random split live as long as the page: the template reads their refs.
const { form, random } = props;
const music = form.music;
const system = useSystemChoice(props.page.system);
</script>

<template>
    <AppNewGameLayout>
        <template #hideResults>
            <AppHideResults v-model="form.hideResults.value" />
        </template>
        <template v-if="page.systems.length > 1" #system>
            <AppSystemSelect v-model="system" :systems="page.systems" />
        </template>
        <template #controls>
            <AppGameControls
                :status="status ?? 'UNKNOWN'"
                :control-enabled="page.features.control"
                :prepared-enabled="page.features.preparedGames"
                :busy="command"
                @load="emit('load')"
                @start="emit('start')"
                @stop="emit('stop')"
                @prepare="emit('prepare')"
            />
        </template>
        <template #games>
            <AppLastGames :games="lastGames" :model-value="lastGame" @select="emit('selectLastGame', $event)" />
        </template>
        <template #print>
            <AppPrintControls
                :actions="page.gateActions"
                @print="emit('print', page.printUrls[$event]!)"
                @show-last-game="emit('showLastGame')"
                @gate-event="emit('gateEvent', $event)"
            />
        </template>
        <template #mode>
            <AppModeSelect v-model="form.modeId.value" :modes="page.modes" plain @shuffle="form.shuffleMode()" />
        </template>
        <template #music>
            <AppMusicSelect
                :options="music.options.value"
                :playlists="page.playlists"
                :grouped="music.grouped.value"
                :use-playlist="music.usePlaylist.value"
                :value="music.value.value"
                :playlist-id="music.playlistId.value"
                @update:value="music.value.value = $event"
                @update:grouped="music.grouped.value = $event"
                @update:use-playlist="music.usePlaylist.value = $event"
                @update:playlist-id="music.playlistId.value = $event"
                @shuffle="music.shuffle()"
                @overview="emit('overview')"
            />
        </template>
        <template v-if="form.mode.value.description" #modeInfo>
            <p>{{ form.mode.value.description }}</p>
        </template>
        <template v-if="form.mode.value.variations.length || form.mode.value.script === 'barvicky' || page.features.gates" #variations>
            <AppCollapse
                v-if="form.mode.value.variations.length"
                v-model:open="variationsOpen"
                :label="langText('setup.variations')"
                open-icon="eye"
                closed-icon="eye-slash"
            >
                <AppVariations :variations="form.mode.value.variations" :chosen="form.variations.value" @set-variation="form.setVariation" />
            </AppCollapse>
            <AppHiddenTeams v-if="form.mode.value.script === 'barvicky'" v-model="form.hiddenTeams.value" />
            <AppGatesButtons v-if="page.features.gates" @start="emit('startGates')" @stop="emit('stopGates')" />
        </template>
        <template #vestsBar>
            <AppTableSelect v-if="tables" :tables="tables" :model-value="form.tableId.value" @update:model-value="emit('chooseTable', $event)" />
            <AppGroupSelect
                v-if="page.groups"
                v-model="form.group.value"
                :groups="form.groupOptions.value"
                :custom-name="form.customGroupName.value"
            />
            <AppMaxSkill v-model="form.maxSkill.value" />
            <AppClearAll @clear="emit('clearAll')" />
        </template>
        <template #vests>
            <AppVestList
                :vests="vests"
                :players="form.entries.value"
                :teams="page.teams"
                :allowed="form.allowedTeams.value"
                :solo="!form.showTeams.value"
                :max-skill="form.maxSkill.value"
                :hide-vip="!form.showVip.value"
                :links="form.links.value"
                :problems="form.problems.value"
                :packs="packs"
                :suggestions="suggestions"
                :packs-url="`/settings/packs?system=${page.system}`"
                @update="form.update"
                @step-skill="form.stepSkill"
                @assign-team="form.assignTeam"
                @clear-player="form.clearPlayer"
                @swap="form.swap"
                @search="emit('search', $event)"
                @query="(vest, text) => emit('query', vest, text)"
                @pick-player="(vest, record) => emit('pickPlayer', vest, record)"
                @vest-status="(vest, value) => emit('vestStatus', vest, value)"
                @charged="emit('charged', $event)"
            />
        </template>
        <template v-if="form.showTeams.value" #random>
            <AppRandomTeams
                v-model:selected="random.selected.value"
                :teams="page.teams"
                :allowed="form.allowedTeams.value"
                :problem="form.problems.value.colours"
                @shuffle="random.shuffle()"
                @shuffle-fair="random.shuffleFair()"
            />
        </template>
        <template v-if="form.showTeams.value" #teams>
            <AppTeamNames :teams="form.teams.value" @set-team-name="(key, name) => form.setTeamName(key as TeamKey, name)" />
        </template>
    </AppNewGameLayout>
</template>
