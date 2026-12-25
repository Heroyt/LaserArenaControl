<script setup lang="ts">
import { onBeforeUnmount, onMounted, onUnmounted, ref, useId, watch } from 'vue';
import AppButton from '../AppButton/AppButton.vue';
import { syncScrollLock } from '../scrollLock';
import './AppDialog.css';

/**
 * A modal dialog on the native `<dialog>` element: the browser closes it on Esc, puts the page behind it out of reach and returns
 * the focus to the control that opened it; the component wraps Tab and Shift+Tab inside it. Attributes (an `id`, for a `commandfor` button) go to the `<dialog>`.
 * Bind `v-model:open`, or open it without code with `<button command="show-modal" commandfor="the-id">`.
 * The focus starts on the first control, the close button, unless a control of the dialog has `autofocus`: put it on the primary control or the
 * first field, and on the safe action (Cancel, Keep) of a destructive confirmation.
 */
const props = withDefaults(
    defineProps<{
        /** The dialog's name, shown as its heading and used as its accessible name. */
        title: string;
        /** The accessible name of the close button. */
        closeLabel?: string;
        /**
         * Who may close it: `any` (Esc, a click outside and the close button), `closerequest` (Esc and the close button) or `none` (only the
         * program and the dialog's own controls, such as a footer button with `command="close"`: there is no close button).
         */
        closedby?: 'any' | 'closerequest' | 'none';
    }>(),
    { closeLabel: 'Close', closedby: 'any' },
);

const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ close: [] }>();

const dialog = ref<HTMLDialogElement>();
const titleId = useId();
let observer: MutationObserver | undefined;

function sync(isOpen: boolean) {
    const element = dialog.value;
    if (!element || element.open === isOpen) return;
    if (isOpen) element.showModal();
    else element.close();
}

function onCancel(event: Event) {
    // `closedby="none"` is also kept in a browser that does not know the attribute yet.
    if (props.closedby === 'none') event.preventDefault();
}

const TABBABLE =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

// APG: Tab on the last control moves to the first, Shift+Tab on the first moves to the last. The browser would leave the page for its own UI.
function onKeydown(event: KeyboardEvent) {
    const element = dialog.value;
    if (event.key !== 'Tab' || !element) return;
    const tabbable = [...element.querySelectorAll<HTMLElement>(TABBABLE)].filter((node) => node.getClientRects().length > 0);
    const first = tabbable[0];
    const last = tabbable[tabbable.length - 1];
    if (!first || !last) return;
    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
}

// The browser delivers `close` a task after the dialog closed: when it was opened again in between, the event is late and the model stays open.
function onClose() {
    if (dialog.value?.open) return;
    open.value = false;
    emit('close');
}

watch(open, sync);

onMounted(() => {
    sync(open.value);
    // The dialog can be opened from outside (an invoker command): the model follows the `open` attribute.
    observer = new MutationObserver(() => {
        if (dialog.value) open.value = dialog.value.open;
        syncScrollLock();
    });
    if (dialog.value) observer.observe(dialog.value, { attributes: true, attributeFilter: ['open'] });
    syncScrollLock();
});

onBeforeUnmount(() => observer?.disconnect());
// The dialog is out of the document now: the lock goes if it was the last modal one.
onUnmounted(syncScrollLock);

defineExpose({
    show: () => (open.value = true),
    close: () => (open.value = false),
});
</script>

<template>
    <dialog ref="dialog" class="app-dialog" :aria-labelledby="titleId" :closedby="closedby" @cancel="onCancel" @keydown="onKeydown" @close="onClose">
        <div class="app-dialog__header">
            <h2 :id="titleId" class="app-dialog__title">{{ title }}</h2>
            <AppButton v-if="closedby !== 'none'" variant="ghost" size="s" :aria-label="closeLabel" @click="open = false">
                <span aria-hidden="true">&times;</span>
            </AppButton>
        </div>
        <div class="app-dialog__body"><slot /></div>
        <div v-if="$slots.footer" class="app-dialog__footer"><slot name="footer" /></div>
    </dialog>
</template>
