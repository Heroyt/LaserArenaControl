<script setup lang="ts">
import { nextTick, ref, useId, watch } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppModal from '../AppModal/AppModal.vue';
import type { PreparedGame, PreparedGameType, TeamDef } from '../gameTypes';
import './AppPreparedGames.css';

/**
 * The prepared games, newest first as the server lists them: each says where it came from (by sign and word, not by its
 * colour alone), puts itself into the form or is deleted. Only "Delete all" asks first.
 */
const props = defineProps<{ games: readonly PreparedGame[]; teams: readonly TeamDef[] }>();
const emit = defineEmits<{ load: [id: number]; delete: [id: number]; deleteAll: [] }>();

const confirming = ref(false);
const id = useId();
const icons: Record<PreparedGameType, string> = {
    prepared: 'floppy-disk',
    'user-local': 'tablet-screen-button',
    'user-public': 'globe',
    loaded: 'upload',
};
function typeName(type: PreparedGameType): string {
    if (type === 'prepared') return langText('drawers.game.type.prepared');
    if (type === 'user-local') return langText('drawers.game.type.local');
    if (type === 'user-public') return langText('drawers.game.type.public');
    return langText('drawers.game.type.loaded');
}
const teamStyle = (key: number | null) => {
    const team = props.teams.find((item) => item.key === key);
    return team ? { '--team-color': team.color, '--team-text': team.textColor } : undefined;
};

const list = ref<HTMLElement>();
const deleteAll = ref<InstanceType<typeof AppColorButton>>();
let deleted: number | null = null;
function remove(game: PreparedGame, index: number) {
    deleted = index;
    emit('delete', game.id);
}
// The deleted card takes the focus with it: it goes to the card that moved into its place.
watch(
    () => props.games.length,
    async (length, before) => {
        const index = deleted;
        deleted = null;
        if (index === null || length >= before) return;
        await nextTick();
        if (document.activeElement && document.activeElement !== document.body && document.activeElement.isConnected) return;
        const buttons = list.value?.querySelectorAll<HTMLElement>('[data-action="delete"]');
        const all: HTMLElement | undefined = deleteAll.value?.$el;
        (buttons?.[Math.min(index, length - 1)] ?? all)?.focus();
    },
);

function confirmed() {
    confirming.value = false;
    emit('deleteAll');
}
</script>

<template>
    <div class="app-prepared-games">
        <AppColorButton
            ref="deleteAll"
            class="app-prepared-games__delete-all"
            color="danger"
            size="l"
            icon="trash"
            :aria-disabled="!games.length || undefined"
            @click="games.length && (confirming = true)"
        >
            {{ langText('drawers.game.deleteAll') }}
        </AppColorButton>
        <p v-if="!games.length" class="app-prepared-games__empty">{{ langText('drawers.game.empty') }}</p>
        <ul v-else ref="list" class="app-prepared-games__list">
            <li v-for="(game, index) in games" :key="game.id" class="app-prepared-games__card" :data-type="game.type">
                <p class="app-prepared-games__type">
                    <i class="fa-solid" :class="`fa-${icons[game.type]}`" aria-hidden="true"></i>
                    {{ typeName(game.type) }}
                </p>
                <div :id="`${id}-${game.id}`" class="app-prepared-games__name">
                    <h3 v-if="game.groupName" class="app-prepared-games__group">{{ game.groupName }}</h3>
                    <span class="app-prepared-games__mode-name">{{ game.modeName }}</span>
                </div>
                <div class="app-prepared-games__actions">
                    <AppColorButton
                        color="success"
                        icon="upload"
                        data-action="load"
                        :label="langText('drawers.game.load')"
                        :aria-describedby="`${id}-${game.id}`"
                        @click="emit('load', game.id)"
                    />
                    <AppColorButton
                        color="danger"
                        icon="trash"
                        data-action="delete"
                        :label="langText('drawers.game.delete')"
                        :aria-describedby="`${id}-${game.id}`"
                        @click="remove(game, index)"
                    />
                </div>
                <ul class="app-prepared-games__players">
                    <li v-for="(player, at) in game.players" :key="at" class="app-prepared-games__player" :style="teamStyle(player.team)">
                        {{ player.name }}
                    </li>
                </ul>
            </li>
        </ul>
        <!-- Outside the drawer: its focus trap must not count the question's buttons. -->
        <Teleport to="body">
            <AppModal v-model:open="confirming" :title="langText('drawers.game.confirmTitle')">
                <p>{{ langText('drawers.game.confirmText') }}</p>
                <template #footer>
                    <AppColorButton color="secondary" autofocus @click="confirming = false">{{
                        langText('drawers.game.confirmKeep')
                    }}</AppColorButton>
                    <AppColorButton color="danger" icon="trash" @click="confirmed">{{ langText('drawers.game.deleteAll') }}</AppColorButton>
                </template>
            </AppModal>
        </Teleport>
    </div>
</template>
