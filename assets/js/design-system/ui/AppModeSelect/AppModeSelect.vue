<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppSelect from '../AppSelect/AppSelect.vue';
import AppTooltip from '../AppTooltip/AppTooltip.vue';
import './AppModeSelect.css';

/**
 * The game mode: the select with a random choice, and the chosen mode's description under it. `plain` leaves the
 * description out, for a layout that shows it elsewhere.
 */
const props = defineProps<{ modes: readonly { id: number; label: string; description: string }[]; plain?: boolean }>();
const model = defineModel<number>({ required: true });
const emit = defineEmits<{ shuffle: [] }>();

const options = computed(() => props.modes.map((mode) => ({ value: mode.id, label: mode.label })));
const description = computed(() => props.modes.find((mode) => mode.id === model.value)?.description ?? '');
</script>

<template>
    <div class="app-mode-select">
        <AppSelect :label="langText('setup.mode.label')" :options="options" :model-value="model" @update:model-value="model = Number($event)">
            <template #after>
                <AppTooltip :text="langText('setup.shuffle')">
                    <AppColorButton color="purple" icon="shuffle" :label="langText('setup.shuffle')" :title="undefined" @click="emit('shuffle')" />
                </AppTooltip>
            </template>
        </AppSelect>
        <p v-if="!plain" class="app-mode-select__description">{{ description }}</p>
    </div>
</template>
