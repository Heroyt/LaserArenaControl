<script setup lang="ts">
import { langText } from '../../../copy';
import AppDialog from '../AppDialog/AppDialog.vue';
import './AppDrawer.css';

/** A panel at the side of the screen: the kit's modal dialog (focus kept inside, Esc, a tap outside closes) along one edge. */
withDefaults(defineProps<{ title: string; side?: 'start' | 'end'; size?: 's' | 'm' | 'l' }>(), { side: 'end', size: 'm' });
const open = defineModel<boolean>('open', { default: false });
</script>

<template>
    <AppDialog v-model:open="open" class="app-drawer" :title="title" :close-label="langText('game.ui.close')" :data-side="side" :data-size="size">
        <slot />
    </AppDialog>
</template>
