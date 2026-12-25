<script setup lang="ts">
import './AppCard.css';
/**
 * A bordered surface with an optional heading, a body and an optional footer. The heading slot holds the heading element
 * (`<h2>`, `<h3>`, ...) so the page keeps its outline; `as` picks the card's own element (`article`, `section`, `li`).
 */
withDefaults(
    defineProps<{
        /** The element to render. */
        as?: string;
        variant?: 'outlined' | 'raised';
    }>(),
    { as: 'div', variant: 'outlined' },
);
</script>

<template>
    <component :is="as" class="app-card" :data-variant="variant">
        <div v-if="$slots.heading" class="app-card__header"><slot name="heading" /></div>
        <div class="app-card__body"><slot /></div>
        <div v-if="$slots.footer" class="app-card__footer"><slot name="footer" /></div>
    </component>
</template>
