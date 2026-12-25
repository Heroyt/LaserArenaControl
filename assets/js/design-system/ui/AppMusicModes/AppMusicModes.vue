<script setup lang="ts">
import { ref } from 'vue';
import { langText } from '../../../copy';
import AppModal from '../AppModal/AppModal.vue';
import './AppMusicModes.css';

/**
 * The public music as cards (art, icon, name, members). A card picks its group (or its one mode), a member picks that
 * mode; either closes. Names and pictures come from the arena; a picture that does not load leaves the plain card.
 */
export interface MusicCard {
    /** The group's name, or the mode's own name. */
    name: string;
    icon?: string | null;
    background?: string | null;
    modes: readonly { id: number; name: string }[];
}

defineProps<{ cards: readonly MusicCard[] }>();
const emit = defineEmits<{ pickGroup: [name: string]; pickMode: [id: number]; close: [] }>();
const open = defineModel<boolean>('open', { default: false });

const broken = ref(new Set<string>());
const shown = (url: string | null | undefined): url is string => !!url && !broken.value.has(url);
const fail = (url: string) => (broken.value = new Set(broken.value).add(url));
// An SVG icon takes the card's white, as today's inline drawing did.
const isSvg = (url: string) => /^data:image\/svg|\.svg(\?|$)/.test(url);

function group(name: string) {
    emit('pickGroup', name);
    open.value = false;
}
function mode(id: number) {
    emit('pickMode', id);
    open.value = false;
}
</script>

<template>
    <AppModal v-model:open="open" class="app-music-modes" size="xl" :title="langText('dialogs.music.title')" @close="emit('close')">
        <p v-if="!cards.length" class="app-music-modes__empty">{{ langText('dialogs.music.empty') }}</p>
        <ul v-else class="app-music-modes__cards">
            <li v-for="card in cards" :key="card.name" class="app-music-modes__card">
                <img
                    v-if="shown(card.background)"
                    class="app-music-modes__background"
                    :src="card.background"
                    alt=""
                    loading="lazy"
                    @error="fail(card.background!)"
                />
                <span
                    v-if="card.icon && isSvg(card.icon)"
                    class="app-music-modes__icon"
                    :style="{ '--icon': `url('${card.icon}')` }"
                    aria-hidden="true"
                ></span>
                <img
                    v-else-if="shown(card.icon)"
                    class="app-music-modes__image-icon"
                    :src="card.icon"
                    alt=""
                    loading="lazy"
                    @error="fail(card.icon!)"
                />
                <button type="button" class="app-music-modes__name" @click="group(card.name)">{{ card.name }}</button>
                <ul v-if="card.modes.length > 1" class="app-music-modes__members">
                    <li v-for="member in card.modes" :key="member.id">
                        <button type="button" class="app-music-modes__member" @click="mode(member.id)">{{ member.name }}</button>
                    </li>
                </ul>
            </li>
        </ul>
    </AppModal>
</template>
