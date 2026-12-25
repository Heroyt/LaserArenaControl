<script setup lang="ts">
import './AppNotice.css';

/**
 * A notice above the page's content (today's vest pack notice): `check` asks to look at something, `bad` says something is lost.
 * The default slot is the advice, `actions` its buttons.
 */
withDefaults(defineProps<{ title: string; tone?: 'check' | 'bad' }>(), { tone: 'check' });
</script>

<template>
    <div class="app-notice" :data-tone="tone" :role="tone === 'bad' ? 'alert' : 'status'">
        <div class="app-notice__text">
            <p class="app-notice__title">{{ title }}</p>
            <div v-if="$slots.default" class="app-notice__body"><slot /></div>
        </div>
        <div v-if="$slots.actions" class="app-notice__actions"><slot name="actions" /></div>
    </div>
</template>
