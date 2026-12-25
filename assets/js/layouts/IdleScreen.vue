<script setup lang="ts">
import type { ActiveGame } from '@/composables/useGameTimer';
import { AppGameTimer } from '@/design-system';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import './IdleScreen.css';

/**
 * The idle screen of the Latte pages: with a game loaded or running and nobody at the page for 15 seconds, the clock and the
 * players cover it. Any touch, key or movement takes it away; Ctrl+X brings it at once. It never covers an open dialog
 * (one that opens or closes starts the 15 seconds again), nor a page that says it must be seen (`covered`).
 */
const props = defineProps<{
    game: ActiveGame | null;
    seconds: number | null;
    /** The page must stay in sight: on the Latte pages, the console is stopped or waits for its results. */
    covered?: boolean;
}>();

const idle = ref(false);
let timer: number | undefined;
const show = () => {
    // Never over a dialog; one that is taken out of the page while open brings no sign, so look again later.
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

watch(
    () => props.covered,
    (covered) => covered && reset(),
);
// A dialog that opens takes the idle screen away, and a closed one gives the page its 15 seconds again.
const dialogs = new MutationObserver((changes) => {
    if (changes.some((change) => change.target instanceof HTMLDialogElement)) reset();
});

onMounted(() => {
    dialogs.observe(document.body, { subtree: true, attributeFilter: ['open'] });
    document.addEventListener('mousemove', reset);
    document.addEventListener('touchstart', reset);
    document.addEventListener('keydown', onKey);
    reset();
});
onBeforeUnmount(() => {
    dialogs.disconnect();
    window.clearTimeout(timer);
    document.removeEventListener('mousemove', reset);
    document.removeEventListener('touchstart', reset);
    document.removeEventListener('keydown', onKey);
});
</script>

<template>
    <!-- A picture of what the gate shows: nothing here is for a screen reader or a click. -->
    <div class="idle-screen" :data-shown="idle && game && !covered ? true : undefined" aria-hidden="true">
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
