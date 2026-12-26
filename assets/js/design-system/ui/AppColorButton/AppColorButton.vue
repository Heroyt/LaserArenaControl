<script setup lang="ts">
import AppButton from '../AppButton/AppButton.vue';
import { installTooltips } from '../tooltips';
import './AppColorButton.css';

/**
 * LAC's button: the kit's AppButton in the arena's colours (today's Bootstrap buttons), filled or outline, with a Font Awesome icon.
 * Without a slot it is an icon button: `label` is then its accessible name and its hint (tooltips.ts). Other attributes go to the button.
 */
withDefaults(
    defineProps<{
        color?: 'primary' | 'secondary' | 'success' | 'danger' | 'warning' | 'info' | 'purple';
        outline?: boolean;
        size?: 's' | 'm' | 'l';
        /** Font Awesome solid icon name, e.g. `print`. */
        icon?: string;
        label?: string;
        disabled?: boolean;
        loading?: boolean;
    }>(),
    { color: 'primary', outline: false, size: 'm', icon: undefined, label: undefined, disabled: false, loading: false },
);

installTooltips();
</script>

<template>
    <AppButton
        class="app-color-button"
        :size="size"
        :disabled="disabled"
        :loading="loading"
        :data-color="color"
        :data-outline="outline || undefined"
        :data-icon-only="!$slots.default || undefined"
        :aria-label="$slots.default ? undefined : label"
        :data-tooltip="$slots.default ? undefined : label"
    >
        <i v-if="loading" class="fa-solid fa-spinner app-color-button__spinner" aria-hidden="true"></i>
        <i v-else-if="icon" class="fa-solid app-color-button__icon" :class="`fa-${icon}`" aria-hidden="true"></i>
        <slot />
    </AppButton>
</template>
