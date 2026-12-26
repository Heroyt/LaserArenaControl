<script setup lang="ts">
import { langText } from '../../../copy';
import AppModal from '../AppModal/AppModal.vue';
import AppRepairForm from '../AppRepairForm/AppRepairForm.vue';
import type { Repair } from '../AppRepairForm/types';

/** "Opraveno": the repair of one vest (`name` as the server names it, "Vesta 2"). */
defineProps<{ name: string; today: string; busy?: boolean; errors?: { at?: string; note?: string } }>();
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ save: [repair: Repair] }>();
</script>

<template>
    <AppModal v-model:open="open" plain :keep-on-backdrop="busy" :title="langText('packs.repair.heading', { name })">
        <!-- A new form for each opening: nothing of the last vest's repair stays in it. -->
        <AppRepairForm v-if="open" :today="today" :busy="busy" :errors="errors" @save="emit('save', $event)" @cancel="open = false" />
    </AppModal>
</template>
