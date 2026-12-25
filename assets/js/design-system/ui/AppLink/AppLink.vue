<script setup lang="ts">
import type { Component } from 'vue';
import '../AppButton/AppButton.css';
import './AppLink.css';

/**
 * A link: an `<a>`, or the component passed in `as` (the router's link, for example Inertia's `Link`), which receives `href`
 * and the other attributes. `variant="button"` gives it the look of an AppButton. Slot: the link's content.
 */
withDefaults(
    defineProps<{
        /** The element or component to render. */
        as?: string | Component;
        href?: string;
        /** `plain` is a text link; `button` looks like an AppButton. */
        variant?: 'plain' | 'button';
        /** The AppButton variant, for `variant="button"`. */
        buttonVariant?: 'primary' | 'secondary' | 'ghost' | 'danger';
        /** The AppButton size, for `variant="button"`. */
        size?: 's' | 'm' | 'l';
    }>(),
    { as: 'a', href: undefined, variant: 'plain', buttonVariant: 'primary', size: 'm' },
);
</script>

<template>
    <component
        :is="as"
        :href="href"
        :class="variant === 'button' ? 'app-button' : 'app-link'"
        :data-variant="variant === 'button' ? buttonVariant : undefined"
        :data-size="variant === 'button' ? size : undefined"
    >
        <slot />
    </component>
</template>
