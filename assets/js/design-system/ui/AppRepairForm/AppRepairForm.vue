<script setup lang="ts">
import { computed, reactive } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppField from '../AppField/AppField.vue';
import AppToggleChips from '../AppToggleChips/AppToggleChips.vue';
import './AppRepairForm.css';
import type { Repair } from './types';

/** What was repaired on a vest, when, and a note. Saving starts the pack's counts anew from that date. */
const props = withDefaults(
    defineProps<{
        today: string;
        busy?: boolean;
        /** What the server refused, shown at the fields. */
        errors?: { at?: string; note?: string };
    }>(),
    { busy: false, errors: () => ({}) },
);
const emit = defineEmits<{ save: [repair: Repair]; cancel: [] }>();

const repair = reactive<Repair>({ parts: [], at: props.today, note: '' });
// Literal keys only: the production build compiles them.
const parts = computed(() => [
    { value: 'battery', label: langText('packs.part.battery') },
    { value: 'cable', label: langText('packs.part.cable') },
    { value: 'radio', label: langText('packs.part.radio') },
    { value: 'sensors', label: langText('packs.part.sensors') },
    { value: 'gun', label: langText('packs.part.gun') },
    { value: 'other', label: langText('packs.part.other') },
]);
</script>

<template>
    <form class="app-repair-form" @submit.prevent="emit('save', { ...repair, parts: [...repair.parts] })">
        <AppToggleChips v-model="repair.parts" :label="langText('packs.column.service')" :options="parts" autofocus />
        <AppField v-model="repair.at" type="date" :label="langText('packs.repair.at')" :max="today" required :error="errors.at" />
        <AppField v-model="repair.note" :label="langText('packs.repair.note')" maxlength="500" :error="errors.note" />
        <p class="app-repair-form__effect">{{ langText('packs.repair.effect') }}</p>
        <div class="app-repair-form__actions">
            <AppColorButton color="secondary" outline @click="emit('cancel')">{{ langText('packs.repair.back') }}</AppColorButton>
            <AppColorButton type="submit" :loading="busy">{{ langText('packs.repair.save') }}</AppColorButton>
        </div>
    </form>
</template>
