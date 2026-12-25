<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import './AppBattery.css';

/** A pack's battery level as the console reads it (0–9), with its history as a small line when there is more than one reading. */
const props = withDefaults(defineProps<{ level: number; empty?: boolean; history?: number[] }>(), { empty: false, history: () => [] });

const points = computed(() => {
    const last = props.history.length - 1;
    return props.history.map((level, i) => `${Math.round(2 + (i * 80) / last)},${Math.round(22 - level * 2.2)}`).join(' ');
});
</script>

<template>
    <span class="app-battery" :data-empty="empty || undefined" :style="{ '--level': level }">
        <span class="app-battery__gauge"><i aria-hidden="true"></i> {{ level }}/9</span>
        <svg
            v-if="history.length > 1"
            class="app-battery__history"
            viewBox="0 0 86 24"
            role="img"
            :aria-label="langText('packs.batteryHistory', { levels: history.join(', ') })"
        >
            <polyline :points="points" />
            <circle cx="82" :cy="Math.round(22 - history[history.length - 1]! * 2.2)" r="2.6" />
        </svg>
    </span>
</template>
