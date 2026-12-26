<script setup lang="ts">
import { computed, nextTick, useId } from 'vue';
import './AppSelect.css';

/**
 * A native `<select>` in LAC's look. `floating` puts the label inside the field (today's Bootstrap floating label). The `before` and
 * `after` slots hold buttons attached to the field (shuffle a mode or music, the music's toggles).
 */
const props = withDefaults(
    defineProps<{
        label: string;
        options: { value: string | number; label: string; group?: string; disabled?: boolean }[];
        floating?: boolean;
        /** `s` is the small select of table rows. */
        size?: 's' | 'm';
        hideLabel?: boolean;
        disabled?: boolean;
        loading?: boolean;
        error?: string;
    }>(),
    { size: 'm', floating: false, hideLabel: false, disabled: false, loading: false, error: undefined },
);
const model = defineModel<string | number | null>({ default: null });

const id = useId();
// One group per run of neighbours, as today's templates write them: the choices keep their order.
// A floating field writes the value itself: the select's own text would stand in the middle, under the label, and moving
// it with padding moves the arrow with it (WebKit ignores the padding altogether).
const shownValue = computed(() => props.options.find((option) => String(option.value) === String(model.value))?.label ?? '');

const groups = computed(() => {
    const result: [string, typeof props.options][] = [];
    for (const option of props.options) {
        const group = option.group ?? '';
        const last = result.at(-1);
        if (last && last[0] === group) last[1].push(option);
        else result.push([group, [option]]);
    }
    return result;
});

// A list opened before the loading began can still be picked from: that choice is not taken.
const chosen = computed({
    get: () => model.value,
    set: (value) => {
        if (!props.loading) model.value = value;
    },
});

// The page may not take the choice (a refused save): the control then shows the model again, not what was picked.
async function restore(event: Event) {
    const select = event.target as HTMLSelectElement;
    await nextTick();
    if (model.value === null) select.selectedIndex = -1;
    else select.value = String(model.value);
}
</script>

<template>
    <div class="app-select" :data-floating="floating || undefined" :data-size="size">
        <label :for="id" class="app-select__label" :class="{ 'visually-hidden': hideLabel }">{{ label }}</label>
        <div class="app-select__row">
            <slot name="before" />
            <span class="app-select__field">
                <select
                    :id="id"
                    v-model="chosen"
                    @change="restore"
                    class="app-select__control"
                    :disabled="disabled"
                    :aria-disabled="loading || undefined"
                    @mousedown="loading && $event.preventDefault()"
                    @keydown="loading && $event.key !== 'Tab' && $event.preventDefault()"
                    :aria-busy="loading || undefined"
                    :aria-invalid="error ? 'true' : undefined"
                    :aria-describedby="error ? `${id}-error` : undefined"
                >
                    <template v-for="([group, items], index) in groups" :key="index">
                        <optgroup v-if="group" :label="group">
                            <option v-for="option in items" :key="option.value" :value="option.value" :disabled="option.disabled">
                                {{ option.label }}
                            </option>
                        </optgroup>
                        <template v-else>
                            <option v-for="option in items" :key="option.value" :value="option.value" :disabled="option.disabled">
                                {{ option.label }}
                            </option>
                        </template>
                    </template>
                </select>
                <span v-if="floating" class="app-select__value" aria-hidden="true">{{ shownValue }}</span>
            </span>
            <slot name="after" />
        </div>
        <p v-if="error" :id="`${id}-error`" class="app-select__error">{{ error }}</p>
    </div>
</template>
