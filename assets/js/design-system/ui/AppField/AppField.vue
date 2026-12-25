<script setup lang="ts">
import AppTextField from '../AppTextField/AppTextField.vue';
import './AppField.css';

/** The kit's text field in today's look: a normal-weight label and the light border of the other controls. Attributes go to the input. */
defineOptions({ inheritAttrs: false });
defineProps<{ label: string; type?: 'text' | 'number' | 'date'; hint?: string; error?: string; disabled?: boolean }>();
const model = defineModel<string>({ default: '' });
</script>

<template>
    <AppTextField v-bind="$attrs" v-model="model" class="app-field" :label="label" :type="type" :hint="hint" :error="error" :disabled="disabled" />
</template>
