<script setup lang="ts">
import { ref } from 'vue';
import { langText } from '../../../copy';
import AppModal from '../AppModal/AppModal.vue';
import './AppMusicModes.css';

/**
 * The public music as cards (art, icon, name, members), straight on the dimmed page as today: no frame, no heading in sight.
 * A card picks its group (or its one mode), a member picks that mode; either closes, as do Esc, the × and a press beside the
 * cards. Names and pictures come from the arena; a picture that does not load leaves the plain card, its name where it was.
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

let pressedBeside = false;
const beside = (event: Event) => !(event.target as Element).closest('.app-music-modes__card');
function press(event: Event) {
    pressedBeside = beside(event);
}
function release(event: MouseEvent) {
    // A press that moved on to a card clicks their common parent: what counts is what it was let go over.
    const under = document.elementFromPoint(event.clientX, event.clientY);
    if (pressedBeside && beside(event) && !under?.closest('.app-music-modes__card')) open.value = false;
}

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
        <!-- A press beside the cards closes: one that starts on a card (or a text selection from it) does not. -->
        <div class="app-music-modes__beside" @pointerdown="press" @click="release">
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
                    <!-- The icon's place is kept whether it loads or not: every name stands at the same height. -->
                    <span v-if="card.icon" class="app-music-modes__icon-place" aria-hidden="true">
                        <span v-if="isSvg(card.icon)" class="app-music-modes__icon" :style="{ '--icon': `url('${card.icon}')` }"></span>
                        <!-- Neither lazy nor decoded later: the icon comes with its card. -->
                        <img
                            v-else-if="shown(card.icon)"
                            class="app-music-modes__image-icon"
                            :src="card.icon"
                            alt=""
                            decoding="sync"
                            @error="fail(card.icon!)"
                        />
                    </span>
                    <button type="button" class="app-music-modes__name" @click="group(card.name)">{{ card.name }}</button>
                    <ul v-if="card.modes.length > 1" class="app-music-modes__members">
                        <li v-for="member in card.modes" :key="member.id">
                            <button type="button" class="app-music-modes__member" @click="mode(member.id)">{{ member.name }}</button>
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </AppModal>
</template>
