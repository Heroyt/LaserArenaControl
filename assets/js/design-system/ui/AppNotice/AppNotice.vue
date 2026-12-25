<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { announce } from '../announce';
import './AppNotice.css';

/**
 * A notice above the page's content (today's vest pack notice): `check` asks to look at something, `bad` says something is lost.
 * The default slot is the advice, `actions` its buttons.
 */
const props = withDefaults(defineProps<{ title: string; tone?: 'check' | 'bad' }>(), { tone: 'check' });

const root = ref<HTMLElement>();
const say = () => announce(root.value?.querySelector('.app-notice__text')?.textContent?.trim() ?? props.title, props.tone === 'bad');
onMounted(say);
watch(() => [props.title, props.tone], say, { flush: 'post' });
</script>

<template>
    <div class="app-notice" :data-tone="tone" ref="root">
        <div class="app-notice__text">
            <p class="app-notice__title">{{ title }}</p>
            <div v-if="$slots.default" class="app-notice__body"><slot /></div>
        </div>
        <div v-if="$slots.actions" class="app-notice__actions"><slot name="actions" /></div>
    </div>
</template>
