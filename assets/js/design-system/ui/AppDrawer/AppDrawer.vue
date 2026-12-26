<script setup lang="ts">
import { langText } from '../../../copy';
import AppDialog from '../AppDialog/AppDialog.vue';
import { useLeave } from '../useLeave';
import './AppDrawer.css';

/**
 * A panel at the side of the screen: the kit's modal dialog (focus kept inside, Esc, a tap outside closes) along one edge.
 * The `edge` slot stands outside the panel on the page's side (today's coloured tab of an open panel).
 */
withDefaults(defineProps<{ title: string; side?: 'start' | 'end'; size?: 's' | 'm' | 'l' }>(), { side: 'end', size: 'm' });
const open = defineModel<boolean>('open', { default: false });
defineSlots<{ default?: () => unknown; edge?: () => unknown }>();
useLeave('dialog');
</script>

<template>
    <AppDialog
        ref="dialog"
        v-model:open="open"
        class="app-drawer"
        :title="title"
        :close-label="langText('game.ui.close')"
        :data-side="side"
        :data-size="size"
    >
        <slot />
        <div v-if="$slots.edge" class="app-drawer__edge"><slot name="edge" /></div>
    </AppDialog>
</template>
