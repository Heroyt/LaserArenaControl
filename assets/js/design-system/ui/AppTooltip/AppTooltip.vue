<script setup lang="ts">
import { TooltipArrow, TooltipContent, TooltipPortal, TooltipProvider, TooltipRoot, TooltipTrigger } from 'reka-ui';
import './AppTooltip.css';

/**
 * A short hint on a control, on hover or keyboard focus (today's dark Bootstrap tooltip). Esc hides it; the pointer can move onto it.
 * A finger does not open it: the control's accessible name must say the same or more. The slot holds one focusable element, which takes
 * the hint's listeners; give it no `title` of its own.
 */
withDefaults(defineProps<{ text: string; side?: 'top' | 'bottom' | 'left' | 'right'; defaultOpen?: boolean }>(), {
    side: 'top',
    defaultOpen: false,
});
</script>

<template>
    <TooltipProvider :delay-duration="300">
        <TooltipRoot :default-open="defaultOpen" ignore-non-keyboard-focus>
            <TooltipTrigger as-child><slot /></TooltipTrigger>
            <TooltipPortal>
                <TooltipContent class="app-tooltip" :side="side" :side-offset="2" :collision-padding="8">
                    {{ text }}
                    <TooltipArrow class="app-tooltip__arrow" />
                </TooltipContent>
            </TooltipPortal>
        </TooltipRoot>
    </TooltipProvider>
</template>
