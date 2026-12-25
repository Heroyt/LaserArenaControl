<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppSelect from '../AppSelect/AppSelect.vue';

/** The LaserGame system of the page; shown only with more than one active system. */
const props = defineProps<{ systems: { id: number; name: string }[] }>();
const model = defineModel<number>({ required: true });
const options = computed(() => props.systems.map((system) => ({ value: system.id, label: system.name })));
</script>

<template>
    <AppSelect
        v-if="systems.length > 1"
        floating
        :label="langText('setup.system')"
        :options="options"
        :model-value="model"
        @update:model-value="model = Number($event)"
    />
</template>
