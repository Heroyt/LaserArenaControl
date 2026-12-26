<script setup lang="ts">
import { ref, watch } from 'vue';
import './AppFold.css';

/**
 * AppCollapse's folding without its header, for a part that has a button of its own: the height goes between none and the
 * content's, not with reduced motion. Closed content is hidden from all; open content that changes is followed at once,
 * nothing is measured. With `lazy` the content is rendered on the first opening.
 */
const props = withDefaults(defineProps<{ open: boolean; lazy?: boolean }>(), { lazy: false });

const rendered = ref(!props.lazy || props.open);
watch(
    () => props.open,
    (open) => {
        if (open) rendered.value = true;
    },
);
</script>

<template>
    <div class="app-fold" :data-open="open || undefined">
        <div class="app-fold__clip">
            <slot v-if="rendered" />
        </div>
    </div>
</template>
