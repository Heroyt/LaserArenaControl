<script setup lang="ts">
import { computed } from 'vue';
import './AppButton.css';

/**
 * A native `<button>`, or an `<a>` when `href` is set. Other attributes (`command`, `commandfor`, `popovertarget`, `aria-*`)
 * go to the element, so native invoker commands work without code.
 */
const props = withDefaults(
    defineProps<{
        variant?: 'primary' | 'secondary' | 'ghost' | 'danger';
        size?: 's' | 'm' | 'l';
        /** The element is a link to this address. */
        href?: string;
        type?: 'button' | 'submit' | 'reset';
        disabled?: boolean;
        /**
         * A pending action: the control stays focusable (a link keeps its `href`), announces `aria-busy` and ignores clicks, middle clicks
         * included. A link's own browser menu (open in a new tab) still works, as on any link.
         */
        loading?: boolean;
    }>(),
    { variant: 'primary', size: 'm', href: undefined, type: 'button', disabled: false, loading: false },
);

const inert = computed(() => props.disabled || props.loading);

// A click on an inert control does nothing, also for listeners added by the parent, and a middle click does not open the link.
function onClick(event: MouseEvent) {
    if (inert.value) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}
</script>

<template>
    <a
        v-if="href !== undefined"
        class="app-button"
        :href="disabled ? undefined : href"
        :role="disabled ? 'link' : undefined"
        :aria-disabled="inert ? 'true' : undefined"
        :aria-busy="loading ? 'true' : undefined"
        :data-variant="variant"
        :data-size="size"
        :data-state="loading ? 'loading' : undefined"
        @click="onClick"
        @auxclick="onClick"
    >
        <slot />
    </a>
    <button
        v-else
        class="app-button"
        :type="type"
        :disabled="disabled"
        :aria-disabled="loading ? 'true' : undefined"
        :aria-busy="loading ? 'true' : undefined"
        :data-variant="variant"
        :data-size="size"
        :data-state="loading ? 'loading' : undefined"
        @click="onClick"
    >
        <slot />
    </button>
</template>
