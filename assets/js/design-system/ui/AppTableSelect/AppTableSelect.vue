<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppSelect from '../AppSelect/AppSelect.vue';
import type { TableOption } from '../gameTypes';

/** The players' table (feature tables); a table where a group sits is marked. */
const props = defineProps<{ tables: readonly TableOption[] }>();
const model = defineModel<number | null>({ default: null });
const options = computed(() => [
    { value: '', label: langText('setup.table.none') },
    ...props.tables.map((table) => ({
        value: table.id,
        label: table.groupId === null ? table.name : langText('setup.table.occupied', { name: table.name }),
    })),
]);
</script>

<template>
    <AppSelect
        floating
        :label="langText('setup.table.label')"
        :options="options"
        :model-value="model ?? ''"
        @update:model-value="model = $event === '' ? null : Number($event)"
    />
</template>
