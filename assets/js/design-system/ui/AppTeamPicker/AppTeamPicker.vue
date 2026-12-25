<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { langText } from '../../../copy';
import type { TeamDef, TeamKey } from '../gameTypes';
import './AppTeamPicker.css';

/**
 * The team of one player: a native radio per team, in the team's colour; a click on the chosen one clears it.
 * `collapsed` shows only the chosen team (narrow rows). It opens on a tap or click, and also on hover or keyboard focus. Team colours and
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

// The first tap on a collapsed picker (collapsed by the prop or by a narrow row) only opens it: a finger cannot hover, and the
// visible team is the chosen one, which a click would clear. Keyboard clicks (detail 0) choose as usual.
function onClickCapture(event: MouseEvent) {
    const element = root.value!;
    if (open.value || event.detail === 0 || element.scrollWidth <= element.clientWidth + 1) return;
    event.preventDefault();
    event.stopPropagation();
    open.value = true;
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
                />
                <span class="app-team-picker__mark" aria-hidden="true"></span>
            </label>
        </div>
    </div>
</template>
