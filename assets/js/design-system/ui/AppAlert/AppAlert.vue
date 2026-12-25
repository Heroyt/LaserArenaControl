<script setup lang="ts">
import { computed } from 'vue';
import './AppAlert.css';

/**
 * A message in the page, in four tones. `danger` and `warning` are `role="alert"` (announced at once); `info` and `success` are
 * `role="status"` (announced politely). Pass a `role` attribute to override. The colour is never the only signal: the title and text say what it is.
 */
const props = withDefaults(
    defineProps<{
        tone?: 'info' | 'success' | 'warning' | 'danger';
        /** A short heading in the alert. */
        title?: string;
    }>(),
    { tone: 'info', title: undefined },
);

const role = computed(() => (props.tone === 'danger' || props.tone === 'warning' ? 'alert' : 'status'));
</script>

<template>
    <div class="app-alert" :role="role" :data-tone="tone">
        <p v-if="title" class="app-alert__title">{{ title }}</p>
        <div class="app-alert__body"><slot /></div>
    </div>
</template>
