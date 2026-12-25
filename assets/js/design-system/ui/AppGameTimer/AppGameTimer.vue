<script setup lang="ts">
import { computed, useId } from 'vue';
import { langText } from '../../../copy';
import './AppGameTimer.css';

/** The time of a game as minutes and seconds: in the header bar, in the live panel or over the whole idle screen. */
const props = withDefaults(defineProps<{ seconds: number | null; size?: 'bar' | 'panel' | 'screen'; label?: string }>(), {
    size: 'bar',
    label: undefined,
});

const id = useId();
const time = computed(() => {
    if (props.seconds === null) return '--:--';
    const total = Math.max(0, Math.floor(props.seconds));
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
});
</script>

<template>
    <div
        class="app-game-timer"
        :data-size="size"
        role="timer"
        :aria-labelledby="label ? id : undefined"
        :aria-label="label ? undefined : langText('game.timer.label')"
    >
        <span v-if="label" :id="id" class="app-game-timer__label">{{ label }}</span>
        <span class="app-game-timer__time">{{ time }}</span>
    </div>
</template>
