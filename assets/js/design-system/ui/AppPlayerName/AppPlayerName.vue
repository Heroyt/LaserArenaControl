<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { langText } from '../../../copy';
import type { PlayerRecord } from '../gameTypes';
import './AppPlayerName.css';

/**
 * A player's name with the suggestions of registered players: the APG combobox with a list under the field.
 *
 * The suggestions come from the parent (`query` asks for them from three characters on, a moment after the typing). In the open list:
 * the arrows move, Enter takes the marked one, Esc and Tab close it. With the list closed the field has today's shortcuts, which only
 * emit: ↑ and ↓ change the stars, Ctrl+1 to 9 the team, Ctrl+S toggles VIP, Ctrl+Backspace or Delete clears the row.
 */
const props = withDefaults(
    defineProps<{
        modelValue: string;
        suggestions?: PlayerRecord[];
        /** A registered player: the name is bold. */
        registered?: boolean;
        label: string;
        invalid?: boolean;
        describedBy?: string;
        /** Today's Tab order: the names by vest number before the other controls. */
        tabindex?: number;
    }>(),
    { suggestions: () => [], registered: false, invalid: false, describedBy: undefined, tabindex: undefined },
);
const emit = defineEmits<{
    'update:modelValue': [value: string];
    query: [text: string];
    pick: [suggestion: PlayerRecord];
    skill: [step: 1 | -1];
    team: [position: number];
    toggleVip: [];
    clear: [];
}>();

const MIN_CHARS = 3;
const DEBOUNCE_MS = 100;
const id = useId();
const focused = ref(false);
/** Esc, a pick or leaving the field close the list until the next typing. */
const dismissed = ref(true);
const active = shallowRef(-1);
const open = computed(() => focused.value && !dismissed.value && props.suggestions.length > 0);
// The first is marked as the list arrives, so that Enter takes it, as on today's page.
watch(
    () => props.suggestions,
    () => (active.value = props.suggestions.length ? 0 : -1),
);

let timer: ReturnType<typeof setTimeout> | undefined;
onBeforeUnmount(() => clearTimeout(timer));

function onInput(event: Event) {
    const value = (event.target as HTMLInputElement).value;
    emit('update:modelValue', value);
    dismissed.value = false;
    active.value = -1;
    clearTimeout(timer);
    const text = value.trim();
    if (text.length < MIN_CHARS) dismissed.value = true;
    else timer = setTimeout(() => emit('query', text), DEBOUNCE_MS);
}

function close() {
    clearTimeout(timer);
    dismissed.value = true;
    active.value = -1;
}

function pick(suggestion: PlayerRecord) {
    close();
    emit('pick', suggestion);
}

async function move(step: 1 | -1) {
    const count = props.suggestions.length;
    active.value = active.value < 0 && step < 0 ? count - 1 : (active.value + step + count) % count;
    await nextTick();
    document.getElementById(`${id}-${active.value}`)?.scrollIntoView({ block: 'nearest' });
}

function onKeydown(event: KeyboardEvent) {
    if (event.isComposing) return;
    if (event.key === 'Enter') {
        // Never the page's: with a list it takes the marked suggestion, without one it does nothing.
        if (open.value && active.value >= 0 && !(event.ctrlKey || event.altKey || event.metaKey || event.shiftKey))
            pick(props.suggestions[active.value]!);
    } else if (event.ctrlKey) {
        const digit = /^Digit([1-9])$/.exec(event.code);
        if (digit) emit('team', Number(digit[1]));
        else if (event.code === 'KeyS') emit('toggleVip');
        else if (event.code === 'Backspace' || event.code === 'Delete') {
            close();
            emit('clear');
        } else return;
    } else if (event.altKey || event.metaKey || event.shiftKey) return;
    else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        const step = event.key === 'ArrowDown' ? 1 : -1;
        if (open.value) void move(step);
        // Today's keys: up raises the stars.
        else emit('skill', step === 1 ? -1 : 1);
    } else if (event.key === 'Escape' && open.value) close();
    else return;
    event.preventDefault();
    // The page's own shortcuts must not see a key the field used.
    event.stopPropagation();
}

function onBlur() {
    focused.value = false;
    close();
}
</script>

<template>
    <div class="app-player-name" :data-open="open || undefined">
        <input
            type="text"
            class="app-player-name__input"
            role="combobox"
            aria-autocomplete="list"
            autocomplete="off"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
            maxlength="12"
            :aria-expanded="open"
            :aria-controls="`${id}-list`"
            :aria-activedescendant="open && active >= 0 ? `${id}-${active}` : undefined"
            :aria-label="label"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
            :tabindex="tabindex"
            :data-registered="registered || undefined"
            :value="modelValue"
            @input="onInput"
            @keydown="onKeydown"
            @focus="focused = true"
            @blur="onBlur"
        />
        <ul v-show="open" :id="`${id}-list`" class="app-player-name__list" role="listbox" :aria-label="langText('setup.suggestions')">
            <!-- A press on an option must not take the focus off the field: the list closes with it. -->
            <li
                v-for="(suggestion, index) in suggestions"
                :id="`${id}-${index}`"
                :key="suggestion.code"
                class="app-player-name__option"
                role="option"
                :aria-selected="index === active"
                @mousedown.prevent
                @click="pick(suggestion)"
            >
                {{ suggestion.code }}: {{ suggestion.nickname }}
            </li>
        </ul>
    </div>
</template>
