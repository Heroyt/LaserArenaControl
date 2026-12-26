<script setup lang="ts">
import { useId } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppSelect from '../AppSelect/AppSelect.vue';
import type { ModeVariation } from '../gameTypes';
import './AppVariations.css';

/**
 * The mode's variations: a button that unfolds them (key V is the page's) and, per variation, joined radio buttons for fewer than five
 * values (small for four) or a select. A mode without variations shows nothing.
 */
defineProps<{ variations: readonly ModeVariation[]; chosen: Readonly<Record<string, string>> }>();
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ setVariation: [variationId: number, suffix: string] }>();

const id = useId();
</script>

<template>
    <div v-if="variations.length" class="app-variations">
        <AppColorButton
            class="app-variations__toggle"
            color="info"
            :icon="open ? 'eye' : 'eye-slash'"
            :aria-expanded="open"
            :aria-controls="`${id}-panel`"
            @click="open = !open"
        >
            {{ langText('setup.variations') }}
        </AppColorButton>
        <div v-show="open" :id="`${id}-panel`" class="app-variations__panel">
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
    </div>
</template>
