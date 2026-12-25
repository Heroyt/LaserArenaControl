<script setup lang="ts">
import { useId } from 'vue';
import { langText } from '../../../copy';
import AppBubble from '../AppBubble/AppBubble.vue';
import './AppTeamNames.css';

/** The teams with players: how many, in the team's colour, and the team's name. The form's `teams`; renaming only emits. */
defineProps<{
    teams: readonly { key: number; color: string; textColor: string; count: number; name: string; error?: 'empty' | 'long' }[];
}>();
const emit = defineEmits<{ setTeamName: [key: number, name: string] }>();

const id = useId();
const message = (error?: 'empty' | 'long') => {
    if (error === 'empty') return langText('setup.teamNames.empty');
    return error === 'long' ? langText('setup.teamNames.long') : undefined;
};
</script>

<template>
    <section class="app-team-names" :aria-labelledby="`${id}-title`">
        <h2 :id="`${id}-title`" class="app-team-names__title">{{ langText('setup.teamNames.title') }}</h2>
        <ul class="app-team-names__list">
            <li v-for="team in teams" :key="team.key" class="app-team-names__team">
                <span
                    :id="`${id}-${team.key}-count`"
                    class="app-team-names__count"
                    :style="{ '--team-color': team.color, '--team-text': team.textColor }"
                >
                    <span class="visually-hidden">{{ langText('setup.teamNames.count', { count: String(team.count) }) }}</span>
                    <span aria-hidden="true">{{ team.count }}</span>
                </span>
                <input
                    type="text"
                    class="app-team-names__name"
                    maxlength="99"
                    autocomplete="off"
                    :value="team.name"
                    :aria-label="langText('setup.teamNames.name', { number: String(team.key + 1) })"
                    :aria-invalid="team.error ? 'true' : undefined"
                    :aria-describedby="`${id}-${team.key}-count ${id}-${team.key}-error`"
                    @input="emit('setTeamName', team.key, ($event.target as HTMLInputElement).value)"
                />
                <AppBubble :id="`${id}-${team.key}-error`" class="app-team-names__bubble" :message="message(team.error)" />
            </li>
        </ul>
    </section>
</template>
