<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue';
import './AppToggleChips.css';

/** Several choices as buttons that stay pressed (today's Bootstrap button checks): native checkboxes in a named group. */
/** `autofocus`: the first chip takes the focus when a dialog opens. */
const props = defineProps<{ label: string; options: { value: string; label: string }[]; autofocus?: boolean }>();
const model = defineModel<string[]>({ default: () => [] });

const root = ref<HTMLFieldSetElement>();
// The dialog has put the focus on its close button by the time its content is mounted. One that is open from the start is shown
// only after its content has mounted, hence the tick.
onMounted(async () => {
    await nextTick();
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
