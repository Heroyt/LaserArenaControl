<script setup lang="ts">
import { onBeforeUnmount, onMounted, useTemplateRef, watch } from 'vue';
import { langText } from '../../../copy';
import { syncScrollLock } from '../scrollLock';
import './AppBusy.css';

/**
 * Work in progress (today's loaders): `overlay` covers the page with a ring until the work is done (loading a game, gates, print),
 * `corner` is a small ring at the top right that lets the staff go on (console commands, saves). `success` and `error` show a mark
 * that the caller keeps for a moment (`useBusy`: 1.2 s). The overlay cannot be closed by the user.
 */
const props = withDefaults(defineProps<{ state: 'idle' | 'loading' | 'success' | 'error'; variant?: 'overlay' | 'corner' }>(), {
    variant: 'overlay',
});

const dialog = useTemplateRef<HTMLDialogElement | HTMLDivElement>('dialog');
function spoken() {
    if (props.state === 'loading') return langText('shell.loading');
    if (props.state === 'success') return langText('game.ui.tone.success');
    if (props.state === 'error') return langText('game.ui.tone.error');
    return '';
}

function sync() {
    const element = dialog.value;
    // The corner mark is no dialog, and the overlay it replaced went without closing: the lock is read again.
    if (!(element instanceof HTMLDialogElement)) return syncScrollLock();
    if (props.state !== 'idle' && !element.open) element.showModal();
    else if (props.state === 'idle' && element.open) element.close();
    else return;
    syncScrollLock();
}
watch(() => [props.state, props.variant], sync, { flush: 'post' });
onMounted(sync);
onBeforeUnmount(() => {
    if (dialog.value instanceof HTMLDialogElement) dialog.value.close();
    syncScrollLock();
});
</script>

<template>
    <component
        :is="variant === 'overlay' ? 'dialog' : 'div'"
        ref="dialog"
        class="app-busy"
        :data-variant="variant"
        :data-state="state"
        :closedby="variant === 'overlay' ? 'none' : undefined"
        :aria-label="variant === 'overlay' ? langText('shell.loading') : undefined"
        @cancel.prevent
    >
        <span class="visually-hidden" role="status">{{ spoken() }}</span>
        <progress v-if="state === 'loading'" class="app-busy__ring" aria-hidden="true"></progress>
        <svg v-else-if="state === 'success'" class="app-busy__mark" viewBox="0 0 70 70" aria-hidden="true">
            <circle cx="35" cy="35" r="24" pathLength="1" />
            <path d="M23 34 34 43 47 27" pathLength="1" />
        </svg>
        <svg v-else-if="state === 'error'" class="app-busy__mark" viewBox="0 0 70 70" aria-hidden="true">
            <circle cx="35" cy="35" r="24" pathLength="1" />
            <path d="M25 25 45 45M45 25 25 45" pathLength="1" />
        </svg>
    </component>
</template>
