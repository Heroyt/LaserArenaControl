<script setup lang="ts">
import { computed, useId } from 'vue';
import { langText } from '../../../copy';
import type { TeamDef, TeamKey } from '../gameTypes';
import './AppTeamPicker.css';

/**
 * The team of one player: a native radio per team, in the team's colour; a click on the chosen one clears it.
 * `collapsed` shows only the chosen team and opens on hover or focus (narrow rows). Team colours and names come from the server.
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

function toggle(key: TeamKey) {
    if (model.value === key) model.value = null;
}
</script>

<template>
    <div
        class="app-team-picker"
        role="radiogroup"
        :aria-label="label ?? langText('game.row.team')"
        :data-collapsed="collapsed || undefined"
        :style="{ '--team-index': index, '--team-count': shown.length }"
    >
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
