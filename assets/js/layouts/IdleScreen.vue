<script setup lang="ts">
import type { ActiveGame } from '@/composables/useGameTimer';
import { AppGameTimer } from '@/design-system';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import './IdleScreen.css';

/**
 * The idle screen of the Latte pages: with a game loaded or running and nobody at the page for 15 seconds, the clock and the
 * players cover it. Any touch, key or movement takes it away; Ctrl+X brings it at once. It never covers an open dialog.
 */
defineProps<{ game: ActiveGame | null; seconds: number | null }>();

const idle = ref(false);
let timer: number | undefined;
const show = () => {
    // Never over a dialog; one that closes by itself brings no key or touch, so look again later.
    if (document.querySelector('dialog[open]')) later();
    else idle.value = true;
};
const later = () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(show, 15_000);
};
const reset = () => {
    idle.value = false;
    later();
};
const onKey = (event: KeyboardEvent) => {
    if (event.ctrlKey && event.key === 'x') show();
    else reset();
};

onMounted(() => {
    document.addEventListener('mousemove', reset);
    document.addEventListener('touchstart', reset);
    document.addEventListener('keydown', onKey);
    reset();
});
onBeforeUnmount(() => {
    window.clearTimeout(timer);
    document.removeEventListener('mousemove', reset);
    document.removeEventListener('touchstart', reset);
    document.removeEventListener('keydown', onKey);
});
</script>

<template>
    <!-- A picture of what the gate shows: nothing here is for a screen reader or a click. -->
    <div class="idle-screen" :data-shown="idle && game ? true : undefined" aria-hidden="true">
        <div v-if="game" class="idle-screen__info">
            <AppGameTimer v-if="seconds !== null" :seconds="seconds" size="screen" />
            <div class="idle-screen__players">
                <span
                    v-for="(player, vest) in game.players"
                    :key="vest"
                    class="idle-screen__player"
                    :class="`text-bg-team-${game.system}-${player.teamNum}`"
                >
                    {{ player.name }}
                </span>
            </div>
        </div>
    </div>
</template>
