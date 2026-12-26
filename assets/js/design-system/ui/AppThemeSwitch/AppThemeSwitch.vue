<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import { installTooltips } from '../tooltips';
import './AppThemeSwitch.css';

/** Switches between light and dark; the page stores the choice and sets data-theme on the root. Today's inverted button. */
const props = defineProps<{ theme: 'light' | 'dark' }>();
defineEmits<{ change: [theme: 'light' | 'dark'] }>();

const next = computed(() => (props.theme === 'light' ? 'dark' : 'light'));
const label = computed(() => (props.theme === 'light' ? langText('shell.theme.toDark') : langText('shell.theme.toLight')));

installTooltips();
</script>

<template>
    <button type="button" class="app-theme-switch" :data-theme-now="theme" :aria-label="label" :data-tooltip="label" @click="$emit('change', next)">
        <i class="fa-solid" :class="theme === 'light' ? 'fa-sun' : 'fa-moon'" aria-hidden="true"></i>
    </button>
</template>
