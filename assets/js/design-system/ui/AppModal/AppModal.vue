<script setup lang="ts">
import { langText } from '../../../copy';
import AppDialog from '../AppDialog/AppDialog.vue';
import './AppModal.css';

/**
 * LAC's dialog: the kit's AppDialog (native modal, focus kept inside, Esc) in today's look. `dismissible: false` is today's
 * static dialog: no × button, Esc and the backdrop do nothing.
 */
withDefaults(defineProps<{ title: string; size?: 'md' | 'xl'; dismissible?: boolean; plain?: boolean }>(), {
    size: 'md',
    dismissible: true,
    plain: false,
});
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ close: [] }>();
</script>

<template>
    <AppDialog
        v-model:open="open"
        class="app-modal"
        :title="title"
        :closedby="dismissible ? 'any' : 'none'"
        :close-label="langText('game.ui.close')"
        :data-size="size"
        :data-dismissible="dismissible"
        :data-plain="plain || undefined"
        @close="emit('close')"
    >
        <slot />
        <template v-if="$slots.footer" #footer><slot name="footer" /></template>
    </AppDialog>
</template>
