<script setup lang="ts">
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppTooltip from '../AppTooltip/AppTooltip.vue';
import './AppHelpButton.css';

/** The round "?" at the bottom left, which opens the help (also key H, the page's concern). */
defineEmits<{ open: [] }>();
</script>

<template>
    <AppTooltip :text="langText('setup.help')" side="right">
        <AppColorButton
            class="app-help-button"
            color="info"
            icon="circle-question"
            :label="langText('setup.help')"
            :title="undefined"
            @click="$emit('open')"
        />
    </AppTooltip>
</template>
