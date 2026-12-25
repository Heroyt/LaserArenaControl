<script setup lang="ts">
import { computed } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import AppSelect from '../AppSelect/AppSelect.vue';
import type { LastGame } from '../gameTypes';

/** "Last games": the newest finished games; choosing one asks to put it into the form. */
const props = withDefaults(defineProps<{ games: LastGame[]; modelValue?: string }>(), { modelValue: '' });
const emit = defineEmits<{ select: [code: string] }>();

const time = (start: string) => {
    const date = new Date(start);
    return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
};
/** Today's line: number, time, mode, how many players and teams, names. */
function line(game: LastGame): string {
    const parts = [
        langTextPlural('setup.players.one', 'setup.players.plural', game.playerCount, { count: game.playerCount }),
        ...(game.teamMode ? [langTextPlural('setup.teamsCount.one', 'setup.teamsCount.plural', game.teamCount, { count: game.teamCount })] : []),
        game.playerNames.join(', '),
    ];
    return `${game.fileNumber} - [${time(game.start)}] ${game.modeName}: ${parts.join(', ')}`;
}
const options = computed(() => [
    { value: '', label: langText('setup.lastGames.choose'), disabled: true },
    ...props.games.map((game) => ({ value: game.code, label: line(game) })),
]);
</script>

<template>
    <AppSelect
        floating
        :label="langText('setup.lastGames.label')"
        :options="options"
        :model-value="modelValue"
        @update:model-value="emit('select', String($event))"
    />
</template>
