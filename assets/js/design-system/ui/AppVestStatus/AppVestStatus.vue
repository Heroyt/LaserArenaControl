<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { langText } from '../../../copy';
import type { Vest } from '../gameTypes';
import './AppVestStatus.css';

/**
 * The staff's mark of one vest (the content of the popover of its number): works, playable, broken, and a note. A change of the mark is
 * emitted at once; the note a moment after the typing stops, on leaving the field, when the panel closes and when the page is left, not
 * on every keystroke. The event names the vest the note was typed for: by the time a closing panel sends, the list shows another one.
 */
const props = defineProps<{ vest: number; status: Vest['status']; info: string }>();
const emit = defineEmits<{ change: [vest: number, value: { status: Vest['status']; info: string }] }>();

const DELAY = 800;
const id = useId();
const status = ref(props.status);
const info = ref(props.info);
let timer: ReturnType<typeof setTimeout> | undefined;
let sent = { status: props.status, info: props.info };
/** The note was typed into since the field was entered. */
let typed = false;

watch(
    () => [props.status, props.info] as const,
    ([newStatus, newInfo]) => {
        sent = { status: newStatus, info: newInfo };
        status.value = newStatus;
        // Typed text stays and wins, also when the server answers an older save late: leaving the field sends it again.
        // Untouched text follows the change, also with the cursor in it, or leaving would send the old one back.
        if (!typed) info.value = newInfo;
    },
);

function send() {
    clearTimeout(timer);
    timer = undefined;
    if (status.value === sent.status && info.value === sent.info) return;
    sent = { status: status.value, info: info.value };
    emit('change', props.vest, { ...sent });
}
function later() {
    typed = true;
    clearTimeout(timer);
    timer = setTimeout(send, DELAY);
}
function leave() {
    send();
    typed = false;
}
onBeforeUnmount(send);
// A full page load unmounts nothing.
onMounted(() => window.addEventListener('pagehide', send));
onBeforeUnmount(() => window.removeEventListener('pagehide', send));

const options = [
    { value: 'ok', label: () => langText('packs.manual.ok') },
    { value: 'playable', label: () => langText('packs.manual.playable') },
    { value: 'broken', label: () => langText('packs.manual.broken') },
] as const;
</script>

<template>
    <div class="app-vest-status">
        <div class="app-vest-status__choice" role="radiogroup" :aria-label="langText('setup.vest.title')">
            <label v-for="option in options" :key="option.value" class="app-vest-status__option" :data-value="option.value">
                <input v-model="status" type="radio" class="visually-hidden" :name="id" :value="option.value" @change="send" />
                {{ option.label() }}
            </label>
        </div>
        <label class="visually-hidden" :for="`${id}-note`">{{ langText('setup.vest.note') }}</label>
        <textarea
            :id="`${id}-note`"
            v-model="info"
            class="app-vest-status__note"
            rows="4"
            :placeholder="langText('setup.vest.note')"
            @input="later"
            @blur="leave"
        ></textarea>
    </div>
</template>
