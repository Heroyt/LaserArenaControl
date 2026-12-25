<script setup lang="ts">
import './AppDrawerTab.css';

/** A coloured tab on the right edge of the screen that opens a side panel. */
defineProps<{ label: string; icon: string; color: 'danger' | 'primary' | 'purple' }>();
</script>

<template>
    <button type="button" class="app-drawer-tab" :data-color="color">
        <i class="fa-solid" :class="`fa-${icon}`" aria-hidden="true"></i>
        <span class="app-drawer-tab__label">{{ label }}</span>
    </button>
</template>
