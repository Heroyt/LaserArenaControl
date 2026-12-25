<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppSelect from '../AppSelect/AppSelect.vue';
import AppTooltip from '../AppTooltip/AppTooltip.vue';
import './AppMusicSelect.css';

/**
 * The game's music: one mode, a group of modes (the server picks one) or a playlist, with the overview of the modes and a random
 * choice. The options are the form's (`useMusicChoice`).
 */
const props = withDefaults(
    defineProps<{
        options: readonly { value: string; name: string; group: string | null }[];
        playlists: readonly { id: number; name: string }[];
        grouped?: boolean;
        usePlaylist?: boolean;
        value: string;
        playlistId?: number | null;
    }>(),
    { grouped: false, usePlaylist: false, playlistId: null },
);
const emit = defineEmits<{
    'update:value': [value: string];
    'update:grouped': [grouped: boolean];
    'update:usePlaylist': [usePlaylist: boolean];
    'update:playlistId': [id: number];
    shuffle: [];
    overview: [];
}>();

const list = computed(() =>
    props.usePlaylist
        ? props.playlists.map((playlist) => ({ value: playlist.id, label: playlist.name }))
        : props.options.map((option) => ({ value: option.value, label: option.name, group: option.group ?? undefined })),
);
function choose(value: string | number | null) {
    if (props.usePlaylist) emit('update:playlistId', Number(value));
    else emit('update:value', String(value));
}
</script>

<template>
    <AppSelect
        class="app-music-select"
        :label="langText('setup.music.label')"
        :options="list"
        :model-value="usePlaylist ? playlistId : value"
        @update:model-value="choose"
    >
        <template #before>
            <AppTooltip :text="langText('setup.music.playlists')">
                <AppColorButton
                    color="info"
                    :outline="!usePlaylist"
                    icon="music"
                    :label="langText('setup.music.playlists')"
                    :title="undefined"
                    :aria-pressed="usePlaylist"
                    @click="emit('update:usePlaylist', !usePlaylist)"
                />
            </AppTooltip>
        </template>
        <template #after>
            <AppTooltip v-if="!usePlaylist" :text="langText('setup.music.group')">
                <AppColorButton
                    color="primary"
                    :outline="!grouped"
                    icon="layer-group"
                    :label="langText('setup.music.group')"
                    :title="undefined"
                    :aria-pressed="grouped"
                    @click="emit('update:grouped', !grouped)"
                />
            </AppTooltip>
            <AppTooltip :text="langText('setup.music.overview')">
                <AppColorButton
                    color="info"
                    icon="eye"
                    :label="langText('setup.music.overview')"
                    :title="undefined"
                    aria-haspopup="dialog"
                    @click="emit('overview')"
                />
            </AppTooltip>
            <AppTooltip :text="langText('setup.shuffle')">
                <AppColorButton color="purple" icon="shuffle" :label="langText('setup.shuffle')" :title="undefined" @click="emit('shuffle')" />
            </AppTooltip>
        </template>
    </AppSelect>
</template>
