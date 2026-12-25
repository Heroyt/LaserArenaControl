<script setup lang="ts">
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui';
import { onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '../AppButton/AppButton.vue';
import './AppMenu.css';
import type { AppMenuItem } from './types';

/**
 * A menu of actions that opens from a button: the APG menu button pattern. The engine (Reka UI) is private to the component: a project's own component may use it directly.
 * Keys: Enter, Space or the Down arrow open it; the arrows (wrapping), Home, End and typing move; Enter or Space choose; Esc closes and the
 * focus returns to the button. It is not modal: the page behind stays in the accessibility tree, and an outside click or Tab closes it.
 * Inside a modal `<dialog>` the menu is rendered into that dialog, which is in the top layer and the only part of the page that is not inert,
 * and Esc closes the menu only, not the dialog.
 */
withDefaults(
    defineProps<{
        /** The button's text. */
        label: string;
        items: AppMenuItem[];
        align?: 'start' | 'center' | 'end';
        disabled?: boolean;
    }>(),
    { align: 'start', disabled: false },
);

const emit = defineEmits<{ select: [id: string] }>();

const open = ref(false);
const trigger = ref<InstanceType<typeof AppButton>>();
const portalTarget = ref<string | HTMLElement>('body');

// Read when the menu opens: the button may have been moved into a dialog since it was mounted.
watch(open, (isOpen) => {
    if (isOpen) {
        const button = trigger.value?.$el as Element | undefined;
        portalTarget.value = button?.closest('dialog') ?? 'body';
        window.addEventListener('keydown', onEscape, true);
    } else {
        window.removeEventListener('keydown', onEscape, true);
    }
});

// Esc belongs to the open menu: cancelling the key keeps a surrounding <dialog> from treating it as its own close request.
function onEscape(event: KeyboardEvent) {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation();
    open.value = false;
}

onBeforeUnmount(() => window.removeEventListener('keydown', onEscape, true));
</script>

<template>
    <DropdownMenuRoot v-model:open="open" :modal="false">
        <DropdownMenuTrigger as-child :disabled="disabled">
            <AppButton ref="trigger" variant="secondary" :disabled="disabled">
                {{ label }}
                <span aria-hidden="true">&#9662;</span>
            </AppButton>
        </DropdownMenuTrigger>
        <DropdownMenuPortal :to="portalTarget">
            <DropdownMenuContent class="app-menu" :align="align" :side-offset="4" loop>
                <DropdownMenuItem
                    v-for="item in items"
                    :key="item.id"
                    class="app-menu__item"
                    :data-variant="item.variant"
                    :disabled="item.disabled"
                    @select="emit('select', item.id)"
                >
                    {{ item.label }}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenuPortal>
    </DropdownMenuRoot>
</template>
