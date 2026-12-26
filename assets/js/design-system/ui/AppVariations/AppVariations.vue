<script setup lang="ts">
import { useId } from 'vue';
import AppSelect from '../AppSelect/AppSelect.vue';
import type { ModeVariation } from '../gameTypes';
import './AppVariations.css';

/**
 * The mode's variations, the content of their collapse: per variation, joined radio buttons for fewer than five values
 * (small for four) or a select.
 */
defineProps<{ variations: readonly ModeVariation[]; chosen: Readonly<Record<string, string>> }>();
const emit = defineEmits<{ setVariation: [variationId: number, suffix: string] }>();

const id = useId();
</script>

<template>
    <div class="app-variations">
        <template v-for="variation in variations" :key="variation.id">
            <fieldset v-if="variation.values.length < 5" class="app-variations__group" :data-many="variation.values.length === 4">
                <legend class="app-variations__name">{{ variation.name }}:</legend>
                <div class="app-variations__values">
                    <label v-for="value in variation.values" :key="value.suffix" class="app-variations__value">
                        <input
                            type="radio"
                            class="visually-hidden"
                            :name="`${id}-${variation.id}`"
                            :value="value.suffix"
                            :checked="chosen[variation.id] === value.suffix"
                            @change="emit('setVariation', variation.id, value.suffix)"
                        />
                        {{ value.label }}
                    </label>
                </div>
            </fieldset>
            <AppSelect
                v-else
                class="app-variations__select"
                :label="`${variation.name}:`"
                :options="variation.values.map((value) => ({ value: value.suffix, label: value.label }))"
                :model-value="chosen[variation.id] ?? null"
                @update:model-value="emit('setVariation', variation.id, String($event))"
            />
        </template>
    </div>
</template>
