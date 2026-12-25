<script setup lang="ts">
import './AppToggleChips.css';

/** Several choices as buttons that stay pressed (today's Bootstrap button checks): native checkboxes in a named group. */
defineProps<{ label: string; options: { value: string; label: string }[] }>();
const model = defineModel<string[]>({ default: () => [] });
</script>

<template>
    <fieldset class="app-toggle-chips">
        <legend class="visually-hidden">{{ label }}</legend>
        <label v-for="option in options" :key="option.value" class="app-toggle-chips__chip">
            <input v-model="model" type="checkbox" class="visually-hidden" :value="option.value" />
            {{ option.label }}
        </label>
    </fieldset>
</template>
