<script setup lang="ts">
import { computed, useId } from 'vue';
import { langText } from '../../../copy';
import AppBubble from '../AppBubble/AppBubble.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import type { TeamDef, TeamKey } from '../gameTypes';
import { installTooltips } from '../tooltips';
import './AppRandomTeams.css';

/** Random split into teams: the colours to use (a multiple choice) and the two ways of splitting. Only emits. */
const props = withDefaults(
    defineProps<{
        teams: readonly TeamDef[];
        allowed?: readonly TeamKey[];
        /** Fewer than two colours are picked (the form's `problems.colours`). */
        problem?: boolean;
    }>(),
    { allowed: undefined, problem: false },
);
const selected = defineModel<TeamKey[]>('selected', { default: () => [] });
const emit = defineEmits<{ shuffle: []; shuffleFair: [] }>();

const id = useId();
const shown = computed(() => (props.allowed ? props.teams.filter((team) => props.allowed?.includes(team.key)) : props.teams));
function toggle(key: TeamKey, on: boolean) {
    selected.value = on ? [...selected.value, key].sort((a, b) => a - b) : selected.value.filter((team) => team !== key);
}

installTooltips();
</script>

<template>
    <section class="app-random-teams" :aria-labelledby="`${id}-title`">
        <h2 :id="`${id}-title`" class="app-random-teams__title">{{ langText('setup.random.title') }}</h2>
        <div class="app-random-teams__colors">
            <fieldset class="app-random-teams__strip" :aria-describedby="problem ? `${id}-problem` : undefined">
                <legend class="visually-hidden">{{ langText('setup.random.colors') }}</legend>
                <label
                    v-for="team in shown"
                    :key="team.key"
                    class="app-random-teams__color"
                    :style="{ '--team-color': team.color, '--team-text': team.textColor }"
                    :data-tooltip="team.defaultName"
                >
                    <input
                        type="checkbox"
                        class="visually-hidden"
                        :aria-label="team.defaultName"
                        :checked="selected.includes(team.key)"
                        @change="toggle(team.key, ($event.target as HTMLInputElement).checked)"
                    />
                    <span class="app-random-teams__mark" aria-hidden="true"></span>
                </label>
            </fieldset>
            <AppBubble :id="`${id}-problem`" :message="problem ? langText('setup.error.twoTeams') : undefined" />
        </div>
        <div class="app-random-teams__buttons">
            <AppColorButton color="purple" icon="shuffle" @click="emit('shuffle')">{{ langText('setup.random.random') }}</AppColorButton>
            <AppColorButton color="success" icon="star" @click="emit('shuffleFair')">{{ langText('setup.random.fair') }}</AppColorButton>
        </div>
    </section>
</template>
