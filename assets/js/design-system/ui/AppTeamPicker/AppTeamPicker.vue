<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { langText } from '../../../copy';
import type { TeamDef, TeamKey } from '../gameTypes';
import { installTooltips } from '../tooltips';
import './AppTeamPicker.css';

/**
 * The team of one player: a native radio per team, in the team's colour; a click on the chosen one clears it.
 * `collapsed` shows only the chosen team (narrow rows). It opens on a tap or click, and also on hover or keyboard focus, over its
 * neighbours. Team colours and
 * names come from the server.
 */
const props = withDefaults(defineProps<{ teams: TeamDef[]; allowed?: TeamKey[]; collapsed?: boolean; label?: string }>(), {
    allowed: undefined,
    collapsed: false,
    label: undefined,
});
const model = defineModel<TeamKey | null>({ default: null });

const id = useId();
const shown = computed(() => (props.allowed ? props.teams.filter((team) => props.allowed?.includes(team.key)) : props.teams));
const index = computed(() =>
    Math.max(
        0,
        shown.value.findIndex((team) => team.key === model.value),
    ),
);

const root = ref<HTMLElement>();
const open = ref(false);
/** When a tap opened it: a second tap of a double tap must not choose (or clear) a team. */
let tapped = -Infinity;
/** Hover or the keyboard opened it and the pointer has not left the collapsed segment's place: the first click there does nothing. */
let fresh = false;
/** The segment that lay under the pointer when it opened (with the row's edge near, not always the chosen one); null when
 *  the keyboard opened it: where the pointer is then says nothing, so the whole place is left alone. */
let opened: number | null = null;
/** Open, the track moves by this: the chosen team (or the first) stays where it was, unless the row's edge is nearer. */
const shift = ref(0);

const collapsedNow = () => root.value!.querySelector<HTMLElement>('.app-team-picker__track')!.offsetWidth > root.value!.clientWidth + 1;
const onSpot = (event: MouseEvent) => {
    const box = root.value!.getBoundingClientRect();
    return event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;
};

function show() {
    if (open.value || !collapsedNow()) return;
    const box = root.value!.getBoundingClientRect();
    const width = root.value!.querySelector<HTMLElement>('.app-team-picker__track')!.offsetWidth;
    // Inside the row (or the page): a team outside it could not be picked.
    const bounds = (root.value!.closest('[data-picker-bounds]') ?? document.documentElement).getBoundingClientRect();
    const left = Math.max(bounds.left, Math.min(box.left - index.value * box.width, bounds.right - width));
    shift.value = left - box.left;
    open.value = true;
}

/** The index of the open track's segment at a point of the screen. */
const segmentAt = (x: number) => {
    const box = root.value!.getBoundingClientRect();
    return Math.floor((x - box.left - shift.value) / box.width);
};

// The first tap on a collapsed picker (collapsed by the prop or by a narrow row) only opens it: a finger cannot hover, and the
// visible team is the chosen one, which a click would clear. Keyboard clicks (detail 0) choose as usual.
function onClickCapture(event: MouseEvent) {
    if (event.detail === 0) return;
    const opens = !open.value && collapsedNow();
    // Without moving, on the collapsed place: nothing. On another team than the one first under the pointer, the pointer (or the
    // finger) has moved there, and that is a choice however soon it comes.
    const ignored =
        open.value &&
        onSpot(event) &&
        (fresh || event.timeStamp - tapped < 350) &&
        (opened === null || [index.value, opened].includes(segmentAt(event.clientX)));
    fresh = false;
    if (!opens && !ignored) return;
    event.preventDefault();
    event.stopPropagation();
    if (opens) {
        show();
        tapped = event.timeStamp;
        opened = segmentAt(event.clientX);
    }
}
// Hover and keyboard focus open it too; the open segments lie over the neighbours, nothing moves.
function onPointerenter(event: PointerEvent) {
    if (event.pointerType !== 'mouse' || open.value) return;
    show();
    fresh = true;
    opened = segmentAt(event.clientX);
}
function onPointermove(event: PointerEvent) {
    if (fresh && !onSpot(event)) fresh = false;
}
function onPointerleave(event: PointerEvent) {
    if (event.pointerType === 'mouse') open.value = false;
}
function onFocusin(event: FocusEvent) {
    if (open.value || !(event.target as Element).matches(':focus-visible')) return;
    show();
    fresh = true;
    opened = null;
}
// Only when the focus went to another element: a press on a segment's label blurs the focused radio first, and closing then
// would move the segment away from under the pointer. A press elsewhere closes it through onOutside.
function onFocusout(event: FocusEvent) {
    const to = event.relatedTarget as Node | null;
    if (to && !root.value!.contains(to)) open.value = false;
}
const onOutside = (event: Event) => {
    if (!root.value?.contains(event.target as Node)) open.value = false;
};
watch(open, (value) => {
    if (value) document.addEventListener('pointerdown', onOutside);
    else document.removeEventListener('pointerdown', onOutside);
});
watch(model, () => (open.value = false));
onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside));

// A click on the chosen radio clears it; a checked radio gets no click from the keyboard, so Space, Delete and Backspace do.
// Space acts on release, as it does natively.
function onClear(event: KeyboardEvent, key: TeamKey) {
    if (model.value !== key) return;
    event.preventDefault();
    // After the browser's own activation: a radio unchecked before it would be checked again.
    setTimeout(() => (model.value = null));
}

function toggle(key: TeamKey) {
    if (model.value === key) model.value = null;
}

installTooltips();
</script>

<template>
    <div
        ref="root"
        class="app-team-picker"
        role="radiogroup"
        :aria-label="label ?? langText('game.row.team')"
        :aria-describedby="`${id}-clear`"
        :data-collapsed="collapsed || undefined"
        :data-open="open || undefined"
        @click.capture="onClickCapture"
        @pointerenter="onPointerenter"
        @pointermove="onPointermove"
        @pointerleave="onPointerleave"
        @focusin="onFocusin"
        @focusout="onFocusout"
        :style="{ '--team-index': index, '--team-count': shown.length, '--team-shift': `${shift}px` }"
    >
        <span :id="`${id}-clear`" class="visually-hidden">{{ langText('game.row.teamClear') }}</span>
        <div class="app-team-picker__track">
            <label
                v-for="team in shown"
                :key="team.key"
                class="app-team-picker__team"
                :style="{ '--team-color': team.color, '--team-text': team.textColor }"
                :data-tooltip="team.defaultName"
            >
                <input
                    type="radio"
                    class="visually-hidden"
                    :name="id"
                    :value="team.key"
                    :checked="model === team.key"
                    :aria-label="team.defaultName"
                    @click="toggle(team.key)"
                    @change="model = team.key"
                    @keyup.space="onClear($event, team.key)"
                    @keydown.delete="onClear($event, team.key)"
                    @keydown.backspace="onClear($event, team.key)"
                />
                <span class="app-team-picker__mark" aria-hidden="true"></span>
            </label>
        </div>
    </div>
</template>
