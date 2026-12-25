<script setup lang="ts">
import { langText } from '../../../copy';
import './AppToast.css';

/** One notification of the toast stack (today's Bootstrap toast): a coloured mark, a title, a message and a close button. */
withDefaults(defineProps<{ message: string; title?: string; tone?: 'info' | 'success' | 'warning' | 'error' }>(), {
    title: undefined,
    tone: 'info',
});
defineEmits<{ close: [] }>();
</script>

<template>
    <div class="app-toast" :data-tone="tone" :role="tone === 'error' ? 'alert' : 'status'">
        <div class="app-toast__header">
            <span class="app-toast__mark" aria-hidden="true"></span>
            <strong class="app-toast__title">{{ title ?? (tone === 'error' ? langText('game.ui.error') : '') }}</strong>
            <button type="button" class="app-toast__close" :aria-label="langText('game.ui.close')" @click="$emit('close')">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
        <p class="app-toast__message">{{ message }}</p>
    </div>
</template>
