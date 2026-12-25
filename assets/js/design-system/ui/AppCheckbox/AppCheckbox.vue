<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';
import './AppCheckbox.css';

// Attributes (`value`, `onChange`, ...) go to the <input>; `class` goes to the wrapper.
defineOptions({ inheritAttrs: false });

/**
 * A labelled checkbox on the native `<input type="checkbox">`: Space toggles it, the label is a real `<label>` (a click on it toggles it),
 * the hint and the error are tied to the input with `aria-describedby`, and an error sets `aria-invalid`. Bind it with `v-model` (a boolean).
 */
const props = withDefaults(
    defineProps<{
        /** The visible label, also the accessible name. Use the `label` slot instead for a label with a link in it. */
        label?: string;
        /** The input's `id`; generated when omitted. */
        id?: string;
        name?: string;
        required?: boolean;
        disabled?: boolean;
        /** Help text under the label, read with the input. */
        hint?: string;
        /** The error message; it marks the input invalid and is read with it. */
        error?: string;
    }>(),
    {
        label: undefined,
        id: undefined,
        name: undefined,
        required: false,
        disabled: false,
        hint: undefined,
        error: undefined,
    },
);

const model = defineModel<boolean>({ default: false });
const attrs = useAttrs();
const generatedId = useId();

const inputId = computed(() => props.id ?? generatedId);
const hintId = computed(() => `${inputId.value}-hint`);
const errorId = computed(() => `${inputId.value}-error`);
// The caller's own `aria-describedby` comes first, then the hint and the error; the caller's `aria-invalid` holds unless there is an error.
const describedBy = computed(
    () => [attrs['aria-describedby'], props.hint ? hintId.value : '', props.error ? errorId.value : ''].filter(Boolean).join(' ') || undefined,
);
const invalid = computed(() => (props.error ? 'true' : (attrs['aria-invalid'] as 'true' | 'false' | boolean | undefined)));

const OWN = new Set(['class', 'aria-describedby', 'aria-invalid']);

function inputAttributes() {
    return Object.fromEntries(Object.entries(attrs).filter(([name]) => !OWN.has(name)));
}
</script>

<template>
    <div class="app-checkbox" :class="attrs.class">
        <input
            v-bind="inputAttributes()"
            :id="inputId"
            v-model="model"
            class="app-checkbox__control"
            type="checkbox"
            :name="name"
            :required="required"
            :disabled="disabled"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
        />
        <label class="app-checkbox__label" :for="inputId">
            <slot name="label">{{ label }}</slot>
        </label>
        <p v-if="hint" :id="hintId" class="app-checkbox__hint">{{ hint }}</p>
        <p v-if="error" :id="errorId" class="app-checkbox__error">{{ error }}</p>
    </div>
</template>
