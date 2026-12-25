<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { langText } from '../../../copy';
import { announce } from '../announce';
import './AppToast.css';

/** One notification of the toast stack (today's Bootstrap toast): a coloured mark, a title, a message and a close button. */
const props = withDefaults(defineProps<{ message: string; title?: string; tone?: 'info' | 'success' | 'warning' | 'error' }>(), {
    title: undefined,
    tone: 'info',
});

const root = ref<HTMLElement>();
const say = () =>
    announce(`${root.value?.querySelector('.app-toast__header')?.textContent?.trim() ?? ''} ${props.message}`.trim(), props.tone === 'error');
onMounted(say);
watch(() => props.message, say, { flush: 'post' });
defineEmits<{ close: [] }>();

// Literal keys only: the production build compiles them.
const toneName = () =>
    ({
        info: langText('game.ui.tone.info'),
        success: langText('game.ui.tone.success'),
        warning: langText('game.ui.tone.warning'),
        error: langText('game.ui.tone.error'),
    })[props.tone];
</script>

<template>
    <div class="app-toast" :data-tone="tone" ref="root">
        <div class="app-toast__header">
            <span class="app-toast__mark" aria-hidden="true"></span>
            <span class="visually-hidden">{{ toneName() }}</span>
            <strong class="app-toast__title">{{ title ?? (tone === 'error' ? langText('game.ui.error') : '') }}</strong>
            <button type="button" class="app-toast__close" :aria-label="langText('game.ui.close')" @click="$emit('close')">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
        <p class="app-toast__message">{{ message }}</p>
        <div v-if="$slots.actions" class="app-toast__actions"><slot name="actions" /></div>
    </div>
</template>
