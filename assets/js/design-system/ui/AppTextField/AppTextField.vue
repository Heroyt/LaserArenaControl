<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';
import './AppTextField.css';

// Attributes (`inputmode`, `maxlength`, `pattern`, `onBlur`, ...) go to the <input>; `class` goes to the wrapper.
defineOptions({ inheritAttrs: false });

/**
 * A labelled text input on the native `<input>`: the label is a real `<label>`, the hint and the error are tied to the input with
 * `aria-describedby`, and an error sets `aria-invalid`. Bind it with `v-model`.
 */
const props = withDefaults(
    defineProps<{
        /** The visible label; it is also the input's accessible name. */
        label: string;
        type?: 'text' | 'email' | 'password' | 'search' | 'tel' | 'url' | 'number' | 'date' | 'time';
        /** The input's `id`; generated when omitted. */
        id?: string;
        name?: string;
        autocomplete?: string;
        required?: boolean;
        disabled?: boolean;
        readonly?: boolean;
        /** Help text under the label, read with the input. */
        hint?: string;
        /** The error message; it marks the input invalid and is read with it. */
        error?: string;
    }>(),
    {
        type: 'text',
        id: undefined,
        name: undefined,
        autocomplete: undefined,
        required: false,
        disabled: false,
        readonly: false,
        hint: undefined,
        error: undefined,
    },
);

const model = defineModel<string>({ default: '' });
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

// The model is the input's text for every type, `number` included, as `<input>.value` is: Vue's v-model would turn a number input's text into a number.
// As v-model does, the text of an IME composition reaches the model when the composition ends, not with each keystroke in it.
function onInput(event: Event) {
    if ((event as InputEvent).isComposing) return;
    model.value = (event.target as HTMLInputElement).value;
}
</script>

<template>
    <div class="app-text-field" :class="attrs.class">
        <label class="app-text-field__label" :for="inputId">
            {{ label }}
            <span v-if="required" class="app-text-field__required" aria-hidden="true">*</span>
        </label>
        <p v-if="hint" :id="hintId" class="app-text-field__hint">{{ hint }}</p>
        <input
            v-bind="inputAttributes()"
            :id="inputId"
            :value="model"
            class="app-text-field__control"
            :type="type"
            :name="name"
            :autocomplete="autocomplete"
            :required="required"
            :disabled="disabled"
            :readonly="readonly"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
            @input="onInput"
            @compositionend="onInput"
        />
        <p v-if="error" :id="errorId" class="app-text-field__error">{{ error }}</p>
    </div>
</template>
