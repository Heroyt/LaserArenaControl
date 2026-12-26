<script setup lang="ts">
import './AppBadge.css';

/** A pill with a state, today's pack badge: the text is the default slot. */
withDefaults(defineProps<{ tone?: 'ok' | 'check' | 'bad' | 'out' | 'playable' }>(), { tone: 'ok' });
</script>

<template>
    <span class="app-badge" :data-tone="tone"><slot /></span>
</template>
