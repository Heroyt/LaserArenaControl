<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppDialog from '../AppDialog/AppDialog.vue';
import { useLeave } from '../useLeave';
import './AppModal.css';

/**
 * LAC's dialog: the kit's AppDialog (native modal, focus kept inside, Esc) in today's look. `dismissible: false` is today's
 * static dialog: no × button, Esc and the backdrop do nothing. A press beside any other dialog closes it; `keepOnBackdrop`
 * opts out while something runs (× and Esc still close).
 */
const props = withDefaults(defineProps<{ title: string; size?: 'md' | 'xl'; dismissible?: boolean; keepOnBackdrop?: boolean; plain?: boolean }>(), {
    size: 'md',
    dismissible: true,
    keepOnBackdrop: false,
    plain: false,
});
const closedby = computed(() => (!props.dismissible ? 'none' : props.keepOnBackdrop ? 'closerequest' : 'any'));
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ close: [] }>();
useLeave('dialog');
</script>

<template>
    <AppDialog
        ref="dialog"
        v-model:open="open"
        class="app-modal"
        :title="title"
        :closedby="closedby"
        :close-label="langText('game.ui.close')"
        :data-size="size"
        :data-plain="plain || undefined"
        @close="emit('close')"
    >
        <slot />
        <template v-if="$slots.footer" #footer><slot name="footer" /></template>
    </AppDialog>
</template>
