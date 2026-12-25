<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { langText } from '../../../copy';
import { announce } from '../announce';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppModal from '../AppModal/AppModal.vue';
import './AppDownloadDialog.css';

/**
 * The console asks whether to try the download of the results again or give them up. Nothing but the page closes it (when
 * the console's state leaves the question). Both buttons wait `lockSeconds` every time it appears, so that nobody gives
 * the results up with a stray press; meanwhile they can be focused, so the keyboard is already on "Retry".
 */
const props = withDefaults(
    defineProps<{
        open: boolean;
        /** The command being sent: its button shows it and both ignore presses. */
        busy?: 'retry' | 'cancel' | null;
        lockSeconds?: number;
    }>(),
    { busy: null, lockSeconds: 15 },
);
const emit = defineEmits<{ retry: []; cancel: [] }>();

const left = ref(0);
let timer: ReturnType<typeof setInterval> | undefined;
function stop() {
    clearInterval(timer);
    timer = undefined;
}
watch(
    () => props.open,
    (open) => {
        stop();
        left.value = open ? props.lockSeconds : 0;
        if (!open || left.value <= 0) return;
        // Counted from the clock: a tab in the background runs its timers late.
        const until = Date.now() + props.lockSeconds * 1000;
        timer = setInterval(() => {
            left.value = Math.max(0, Math.ceil((until - Date.now()) / 1000));
            if (left.value > 0) return;
            stop();
            announce(langText('dialogs.download.unlocked'));
        }, 250);
    },
    { immediate: true },
);
onBeforeUnmount(stop);

const locked = computed(() => left.value > 0);
function press(command: 'retry' | 'cancel') {
    if (locked.value || props.busy) return;
    if (command === 'retry') emit('retry');
    else emit('cancel');
}
</script>

<template>
    <AppModal :open="open" :title="langText('dialogs.download.title')" :dismissible="false">
        <p>{{ langText('dialogs.download.text') }}</p>
        <p>{{ langText('dialogs.download.cancelText') }}</p>
        <!-- Not a live region: said once by the dialog's opening and by "unlocked", not every second. Its line stays when
             it is over, so the buttons do not move under a finger. -->
        <p class="app-download-dialog__wait" :data-over="!locked || undefined">{{ langText('dialogs.download.wait', { seconds: String(left) }) }}</p>
        <template #footer>
            <AppColorButton
                color="primary"
                autofocus
                data-action="retry"
                :loading="busy === 'retry'"
                :aria-disabled="locked || busy !== null || undefined"
                @click="press('retry')"
            >
                {{ langText('dialogs.download.retry') }}
            </AppColorButton>
            <AppColorButton
                color="danger"
                data-action="cancel"
                :loading="busy === 'cancel'"
                :aria-disabled="locked || busy !== null || undefined"
                @click="press('cancel')"
            >
                {{ langText('dialogs.download.cancel') }}
            </AppColorButton>
        </template>
    </AppModal>
</template>
