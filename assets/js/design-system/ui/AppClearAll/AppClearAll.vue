<script setup lang="ts">
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppTooltip from '../AppTooltip/AppTooltip.vue';
import './AppClearAll.css';

/** "Delete all": clears the whole form at once, without a question (the owner's answer). */
defineEmits<{ clear: [] }>();
</script>

<template>
    <AppTooltip :text="langText('setup.clearAll')">
        <AppColorButton
            class="app-clear-all"
            color="danger"
            size="l"
            icon="trash"
            :label="langText('setup.clearAll')"
            :title="undefined"
            @click="$emit('clear')"
        />
    </AppTooltip>
</template>
