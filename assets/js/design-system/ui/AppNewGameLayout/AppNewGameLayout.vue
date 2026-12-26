<script setup lang="ts">
import './AppNewGameLayout.css';

/**
 * The grid of the new game page, today's arrangement by the width it has: two columns from about 1000 px of content, and narrower
 * (an iPad held upright) the vest column over the whole width with the game's settings above it. The slots are written in the order
 * of reading; a slot without content takes no place.
 */
const AREAS = [
    'hideResults',
    'system',
    'controls',
    'games',
    'print',
    'mode',
    'music',
    'modeInfo',
    'variations',
    'vestsBar',
    'vests',
    'random',
    'teams',
] as const;
defineSlots<Partial<Record<(typeof AREAS)[number], () => unknown>>>();
</script>

<template>
    <div class="app-new-game-layout">
        <div class="app-new-game-layout__grid">
            <template v-for="area in AREAS" :key="area">
                <div v-if="$slots[area]" class="app-new-game-layout__area" :data-area="area"><slot :name="area" /></div>
            </template>
        </div>
    </div>
</template>
