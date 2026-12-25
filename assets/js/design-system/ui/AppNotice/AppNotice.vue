<script setup lang="ts">
import { onMounted, onUpdated, ref } from 'vue';
import { announce, sentences } from '../announce';
import './AppNotice.css';

/**
 * A notice above the page's content (today's vest pack notice): `check` asks to look at something, `bad` says something is lost.
 * The default slot is the advice, `actions` its buttons.
 */
const props = withDefaults(defineProps<{ title: string; tone?: 'check' | 'bad' }>(), { tone: 'check' });

const body = ref<HTMLElement>();
let said = '';
// Each line of the body is a sentence of its own: the text of the elements would run together. Said again when the tone,
// the title or the slot's content changes.
const say = () => {
    // A block of the body is a sentence of its own; text and inline elements around it belong together.
    const lines = [''];
    for (const node of body.value?.childNodes ?? []) {
        if (node.nodeType === Node.COMMENT_NODE) continue; // Vue's anchors
        if (node instanceof Element && !getComputedStyle(node).display.startsWith('inline')) lines.push(node.textContent ?? '', '');
        else lines[lines.length - 1] += node.textContent ?? '';
    }
    const text = sentences([props.title, ...lines]);
    if (`${props.tone} ${text}` === said) return;
    said = `${props.tone} ${text}`;
    announce(text, props.tone === 'bad');
};
onMounted(say);
onUpdated(say);
</script>

<template>
    <div class="app-notice" :data-tone="tone">
        <div class="app-notice__text">
            <p class="app-notice__title">{{ title }}</p>
            <div v-if="$slots.default" ref="body" class="app-notice__body"><slot /></div>
        </div>
        <div v-if="$slots.actions" class="app-notice__actions"><slot name="actions" /></div>
    </div>
</template>
