<script setup lang="ts">
import { reactive, watch } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppField from '../AppField/AppField.vue';
import './AppThresholdForm.css';

/** The battery levels (0–9) at which "Stav vest" warns; an empty "empty" level follows the console. */
const props = withDefaults(
    defineProps<{
        charge: number;
        empty: number | null;
        consoleLevel: number;
        busy?: boolean;
        /** What the server refused, shown at the fields. */
        errors?: { charge?: string; empty?: string };
    }>(),
    { busy: false, errors: () => ({}) },
);
const emit = defineEmits<{ save: [levels: { charge: number; empty: number | null }] }>();

const form = reactive({ charge: '', empty: '' });
watch(
    () => [props.charge, props.empty],
    () => {
        form.charge = String(props.charge);
        form.empty = props.empty === null ? '' : String(props.empty);
    },
    { immediate: true },
);
// A number input hands over a number although its model is a string.
const submit = () => emit('save', { charge: Number(form.charge), empty: String(form.empty) === '' ? null : Number(form.empty) });
</script>

<template>
    <form class="app-threshold-form" @submit.prevent="submit">
        <h3 class="app-threshold-form__title">{{ langText('packs.thresholds.heading') }}</h3>
        <div class="app-threshold-form__fields">
            <AppField
                v-model="form.charge"
                type="number"
                min="0"
                max="9"
                required
                :error="errors.charge"
                :label="langText('packs.thresholds.charge')"
            />
            <AppField
                v-model="form.empty"
                type="text"
                inputmode="numeric"
                pattern="[0-9]"
                min="0"
                max="9"
                :placeholder="String(consoleLevel)"
                :label="langText('packs.thresholds.empty')"
                :hint="langText('packs.thresholds.emptyHint')"
                :error="errors.empty"
            />
            <AppColorButton type="submit" class="app-threshold-form__save" :loading="busy">{{ langText('packs.thresholds.save') }}</AppColorButton>
        </div>
    </form>
</template>
