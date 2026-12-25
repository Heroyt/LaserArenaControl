<script setup lang="ts">
import { onMounted, ref } from 'vue';
import './AppToggleChips.css';

/** Several choices as buttons that stay pressed (today's Bootstrap button checks): native checkboxes in a named group. */
/** `autofocus`: the first chip takes the focus when a dialog opens. */
const props = defineProps<{ label: string; options: { value: string; label: string }[]; autofocus?: boolean }>();
const model = defineModel<string[]>({ default: () => [] });

const root = ref<HTMLFieldSetElement>();
// The dialog is shown before its content is rendered, so it has already put the focus on its close button.
onMounted(() => {
    if (props.autofocus && root.value?.closest('dialog:modal')) root.value.querySelector('input')?.focus();
});
</script>

<template>
    <fieldset ref="root" class="app-toggle-chips">
        <legend class="visually-hidden">{{ label }}</legend>
        <label v-for="option in options" :key="option.value" class="app-toggle-chips__chip">
            <input v-model="model" type="checkbox" class="visually-hidden" :value="option.value" />
            {{ option.label }}
        </label>
    </fieldset>
</template>
