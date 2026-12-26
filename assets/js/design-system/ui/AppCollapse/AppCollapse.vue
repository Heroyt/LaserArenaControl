<script setup lang="ts">
import { useId } from 'vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import './AppCollapse.css';
import AppFold from './AppFold.vue';

/**
 * A setting that folds: a full-width button as its header and the panel under it, one shape when open. Opening and closing
 * are animated (not with reduced motion). A closed panel is out of the tab order and of the accessibility tree; with `lazy`
 * its content is rendered on the first opening. The focus stays where it was.
 */
withDefaults(
    defineProps<{
        label: string;
        color?: 'primary' | 'secondary' | 'success' | 'danger' | 'warning' | 'info' | 'purple';
        /** Font Awesome solid icon names of the open and the closed state. */
        openIcon?: string;
        closedIcon?: string;
        disabled?: boolean;
        lazy?: boolean;
    }>(),
    { color: 'info', openIcon: 'chevron-up', closedIcon: 'chevron-down', disabled: false, lazy: false },
);
const open = defineModel<boolean>('open', { default: false });

const id = useId();
</script>

<template>
    <div class="app-collapse" :data-open="open || undefined">
        <AppColorButton
            class="app-collapse__toggle"
            :color="color"
            :icon="open ? openIcon : closedIcon"
            :disabled="disabled"
            :aria-expanded="open"
            :aria-controls="`${id}-panel`"
            @click="open = !open"
        >
            {{ label }}
        </AppColorButton>
        <AppFold :id="`${id}-panel`" :open="open" :lazy="lazy">
            <div class="app-collapse__body">
                <slot />
            </div>
        </AppFold>
    </div>
</template>
