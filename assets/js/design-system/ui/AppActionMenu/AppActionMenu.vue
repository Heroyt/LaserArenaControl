<script setup lang="ts">
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui';
import { onBeforeUnmount, ref, watch } from 'vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import './AppActionMenu.css';

/**
 * A menu of actions behind a button with a caret, in LAC's colours (today's Bootstrap dropdown: print ×3 to ×5, result board).
 * The kit's `AppMenu` with a button of its own: Enter, Space or the Down arrow open it, the arrows, Home, End and typing move, Enter or
 * Space choose, Esc and Tab close it; after Esc or a choice the focus returns to the button.
 */
withDefaults(
    defineProps<{
        /** The button's accessible name and tooltip. */
        label: string;
        items: { id: string; label: string; icon?: string }[];
        color?: 'primary' | 'secondary' | 'success' | 'danger' | 'warning' | 'info' | 'purple';
        disabled?: boolean;
    }>(),
    { color: 'info', disabled: false },
);
const emit = defineEmits<{ select: [id: string] }>();

const open = ref(false);
// Esc belongs to the open menu: cancelling the key keeps a surrounding <dialog> from closing with it.
function onEscape(event: KeyboardEvent) {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation();
    open.value = false;
}
watch(open, (value) => {
    if (value) window.addEventListener('keydown', onEscape, true);
    else window.removeEventListener('keydown', onEscape, true);
});
onBeforeUnmount(() => window.removeEventListener('keydown', onEscape, true));
</script>

<template>
    <DropdownMenuRoot v-model:open="open" :modal="false">
        <DropdownMenuTrigger as-child :disabled="disabled">
            <AppColorButton class="app-action-menu__trigger" :color="color" size="l" :disabled="disabled" :aria-label="label" :data-tooltip="label">
                <slot />
                <span class="app-action-menu__caret" aria-hidden="true"></span>
            </AppColorButton>
        </DropdownMenuTrigger>
        <DropdownMenuPortal>
            <DropdownMenuContent class="app-action-menu" align="start" sticky="always" :side-offset="2" :collision-padding="8" loop>
                <DropdownMenuItem v-for="item in items" :key="item.id" class="app-action-menu__item" @select="emit('select', item.id)">
                    <i v-if="item.icon" class="fa-solid" :class="`fa-${item.icon}`" aria-hidden="true"></i>
                    {{ item.label }}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenuPortal>
    </DropdownMenuRoot>
</template>
