<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { langText } from '../../../copy';
import type { TeamDef, TeamKey } from '../gameTypes';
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

const collapsedNow = () => root.value!.querySelector<HTMLElement>('.app-team-picker__track')!.offsetWidth > root.value!.clientWidth + 1;

// The first tap on a collapsed picker (collapsed by the prop or by a narrow row) only opens it: a finger cannot hover, and the
// visible team is the chosen one, which a click would clear. Keyboard clicks (detail 0) choose as usual.
function onClickCapture(event: MouseEvent) {
    if (event.detail === 0) return;
    const opens = !open.value && collapsedNow();
    if (!opens && !(open.value && event.timeStamp - tapped < 350)) return;
    event.preventDefault();
    event.stopPropagation();
    if (opens) {
        open.value = true;
        tapped = event.timeStamp;
    }
}
// Hover and keyboard focus open it too; the open segments lie over the neighbours, nothing moves.
function onPointer(event: PointerEvent, inside: boolean) {
    if (event.pointerType === 'mouse') open.value = inside;
}
function onFocusin(event: FocusEvent) {
    if ((event.target as Element).matches(':focus-visible')) open.value = true;
}
function onFocusout(event: FocusEvent) {
    if (!root.value!.contains(event.relatedTarget as Node | null)) open.value = false;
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
        @pointerenter="onPointer($event, true)"
        @pointerleave="onPointer($event, false)"
        @focusin="onFocusin"
        @focusout="onFocusout"
        :style="{ '--team-index': index, '--team-count': shown.length }"
    >
        <span :id="`${id}-clear`" class="visually-hidden">{{ langText('game.row.teamClear') }}</span>
        <div class="app-team-picker__track">
            <label
                v-for="team in shown"
                :key="team.key"
                class="app-team-picker__team"
                :style="{ '--team-color': team.color, '--team-text': team.textColor }"
                :title="team.defaultName"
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
