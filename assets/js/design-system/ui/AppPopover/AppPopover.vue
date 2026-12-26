<script setup lang="ts">
import { PopoverAnchor, PopoverArrow, PopoverContent, PopoverPortal, PopoverRoot } from 'reka-ui';
import { shallowRef, watch } from 'vue';
import './AppPopover.css';

/**
 * A small panel beside an element of the page: the anchor is any element (the button that asked for it, of another component).
 * Esc and a press outside close it and the focus returns to where it was; a press outside a panel without `dim` leaves the focus where
 * the press put it. `dim` darkens the page behind, keeps the focus in the panel and lets nothing else be pressed.
 */
const props = withDefaults(
    defineProps<{
        anchor?: HTMLElement | null;
        /** The dialog's accessible name. */
        label: string;
        /** Shown in a header of the panel. */
        title?: string;
        side?: 'top' | 'bottom' | 'left' | 'right';
        align?: 'start' | 'center' | 'end';
        dim?: boolean;
    }>(),
    { anchor: null, title: undefined, side: 'bottom', align: 'center', dim: false },
);
const open = defineModel<boolean>('open', { required: true });

/** The width a panel beside its anchor is taken to need (22rem). */
const BESIDE_PX = 352;
const placed = shallowRef(props.side);
let from: HTMLElement | null = null;
let outside = false;
watch(
    open,
    (value) => {
        if (!value) return;
        from = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        outside = false;
        // The engine flips a panel to the other side, not below: with room on neither side (a narrow window) it opens below.
        const beside = props.side === 'left' || props.side === 'right';
        const box = beside ? props.anchor?.getBoundingClientRect() : undefined;
        const narrow = box && box.left < BESIDE_PX && document.documentElement.clientWidth - box.right < BESIDE_PX;
        placed.value = narrow ? 'bottom' : props.side;
    },
    { immediate: true },
);

function onInteractOutside(event: Event) {
    // A press on the anchor is the anchor's own: the button closes the panel itself, it does not close and open it again.
    if (props.anchor?.contains(event.target as Node)) event.preventDefault();
    else outside = !props.dim;
}

function onCloseAutoFocus(event: Event) {
    event.preventDefault();
    if (!outside) (from?.isConnected && from !== document.body ? from : props.anchor)?.focus({ preventScroll: true });
}
</script>

<template>
    <PopoverRoot v-model:open="open" :modal="dim">
        <PopoverAnchor :reference="anchor ?? undefined" />
        <PopoverPortal>
            <div v-if="dim && open" class="app-popover__backdrop" aria-hidden="true"></div>
            <PopoverContent
                class="app-popover"
                :side="placed"
                :align="align"
                :side-offset="4"
                :collision-padding="8"
                sticky="always"
                :aria-label="label"
                :aria-modal="dim || undefined"
                @interact-outside="onInteractOutside"
                @close-auto-focus="onCloseAutoFocus"
            >
                <p v-if="title" class="app-popover__title">{{ title }}</p>
                <div class="app-popover__body"><slot /></div>
                <PopoverArrow class="app-popover__arrow" :width="14" :height="7" />
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
