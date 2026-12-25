<script setup lang="ts">
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui';
import AppButton from '../AppButton/AppButton.vue';
import './AppMenu.css';
import type { AppMenuItem } from './types';

/**
 * A menu of actions that opens from a button: the APG menu button pattern. The engine (Reka UI) is private to the component: a project's own component may use it directly.
 * Keys: Enter, Space or the Down arrow open it; the arrows (wrapping), Home, End and typing move; Enter or Space choose; Esc closes and the
 * focus returns to the button. It is not modal: the page behind stays in the accessibility tree, and an outside click or Tab closes it.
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
</script>

<template>
    <DropdownMenuRoot :modal="false">
        <DropdownMenuTrigger as-child :disabled="disabled">
            <AppButton variant="secondary" :disabled="disabled">
                {{ label }}
                <span aria-hidden="true">&#9662;</span>
            </AppButton>
        </DropdownMenuTrigger>
        <DropdownMenuPortal>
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
