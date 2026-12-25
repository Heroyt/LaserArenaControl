<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppActionMenu from '../AppActionMenu/AppActionMenu.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppTooltip from '../AppTooltip/AppTooltip.vue';
import './AppPrintControls.css';

/**
 * The print buttons (the last game, one or two copies, three to five in a menu) and the result board's actions, joined as today.
 * Only emits: the page prints and calls the gates.
 */
const props = withDefaults(
    defineProps<{
        /** Events of the result board's screens (feature gates); "show the last game" is always there. */
        actions?: string[];
    }>(),
    { actions: () => [] },
);
const emit = defineEmits<{ print: [copies: number]; showLastGame: []; gateEvent: [name: string] }>();

const INLINE = [1, 2];
const copies = [3, 4, 5].map((count) => ({ id: String(count), label: `× ${count}` }));
/** A menu id that no screen's event can take. */
const LAST = 'last-game\u0000';
const board = computed(() => [
    { id: LAST, label: langText('setup.print.showLast'), icon: 'bullseye' },
    ...props.actions.map((name) => ({ id: name, label: name })),
]);
</script>

<template>
    <div class="app-print-controls" role="group" :aria-label="langText('setup.print.label')">
        <AppTooltip v-for="count in INLINE" :key="count" :text="langText('setup.print.copies', { copies: String(count) })">
            <AppColorButton
                class="app-print-controls__print"
                color="info"
                size="l"
                icon="print"
                :aria-label="langText('setup.print.copies', { copies: String(count) })"
                :title="undefined"
                @click="emit('print', count)"
            >
                × {{ count }}
            </AppColorButton>
        </AppTooltip>
        <AppActionMenu :label="langText('setup.print.more')" :items="copies" @select="emit('print', Number($event))">
            <i class="fa-solid fa-print" aria-hidden="true"></i> ×
        </AppActionMenu>
        <AppActionMenu
            :label="langText('setup.print.board')"
            :items="board"
            color="secondary"
            @select="$event === LAST ? emit('showLastGame') : emit('gateEvent', $event)"
        >
            <i class="fa-solid fa-display" aria-hidden="true"></i>
        </AppActionMenu>
    </div>
</template>
