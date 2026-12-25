<script setup lang="ts">
// A link that is visible only while it has the focus: the first stop of a page, to the element with the id `main`.
import './AppSkipLink.css';

defineProps<{
    href?: string;
}>();
</script>

<template>
    <a class="app-skip-link" :href="href ?? '#main'"><slot /></a>
</template>
