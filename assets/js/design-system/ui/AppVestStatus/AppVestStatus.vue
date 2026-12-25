<script setup lang="ts">
import { onBeforeUnmount, ref, useId, watch } from 'vue';
import { langText } from '../../../copy';
import type { Vest } from '../gameTypes';
import './AppVestStatus.css';

/**
 * The staff's mark of one vest (the content of the popover of its number): works, playable, broken, and a note. A change of the mark is
 * emitted at once; the note a moment after the typing stops, on leaving the field and when the panel closes, not on every keystroke.
 */
const props = defineProps<{ status: Vest['status']; info: string }>();
const emit = defineEmits<{ change: [value: { status: Vest['status']; info: string }] }>();

const DELAY = 800;
const id = useId();
const status = ref(props.status);
const info = ref(props.info);
let timer: ReturnType<typeof setTimeout> | undefined;
let sent = { status: props.status, info: props.info };

watch(
    () => [props.status, props.info] as const,
    ([newStatus, newInfo]) => {
        sent = { status: newStatus, info: newInfo };
        status.value = newStatus;
        // What is being typed stays.
        if (timer === undefined) info.value = newInfo;
    },
);

function send() {
    clearTimeout(timer);
    timer = undefined;
    if (status.value === sent.status && info.value === sent.info) return;
    sent = { status: status.value, info: info.value };
    emit('change', { ...sent });
}
function later() {
    clearTimeout(timer);
    timer = setTimeout(send, DELAY);
}
onBeforeUnmount(send);

const options = [
    { value: 'ok', label: () => langText('setup.vest.ok') },
    { value: 'playable', label: () => langText('setup.vest.playable') },
    { value: 'broken', label: () => langText('setup.vest.broken') },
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
            @blur="send"
        ></textarea>
    </div>
</template>
