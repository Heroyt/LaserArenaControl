<script setup lang="ts">
import './AppBubble.css';

/**
 * A validation bubble over the control it speaks about (today's red Bootstrap tooltip). The parent is positioned and the bubble sits
 * above its middle. The element is a live region that is always in the page, so that a message is announced when it appears.
 * It takes no pointer events: a tap goes to what lies under it.
 */
withDefaults(
    defineProps<{
        message?: string;
        /** `danger` blocks what the user asked for; `warning` only tells. */
        tone?: 'danger' | 'warning';
        /** For `aria-describedby` of the control. */
        id?: string;
    }>(),
    { message: undefined, tone: 'danger', id: undefined },
);
</script>

<template>
    <div :id="id" class="app-bubble" :role="tone === 'danger' ? 'alert' : 'status'" :data-tone="tone">
        <span v-if="message" class="app-bubble__text">{{ message }}</span>
    </div>
</template>
