<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppField from '../AppField/AppField.vue';
import type { GroupSelection, GroupSummary, TeamDef } from '../gameTypes';
import AppGroupCard from './AppGroupCard.vue';
import './AppGroups.css';

/**
 * The groups of the arena: a new one, then each group's card. The name of a new group stays in the field until the page
 * clears it (after it was made).
 */
const props = defineProps<{ groups: readonly GroupSummary[]; vests: number; teams: readonly TeamDef[] }>();
const emit = defineEmits<{
    create: [name: string];
    rename: [id: number, name: string];
    disable: [id: number];
    loadPlayers: [selection: GroupSelection];
    detail: [id: number];
}>();
const newName = defineModel<string>('newName', { default: '' });

const missing = ref(false);
function create() {
    missing.value = !newName.value.trim();
    if (!missing.value) emit('create', newName.value.trim());
}

const cards = new Map<number, InstanceType<typeof AppGroupCard>>();
function setCard(id: number, card: unknown) {
    if (card) cards.set(id, card as InstanceType<typeof AppGroupCard>);
    else cards.delete(id);
}
defineExpose({
    /** The group as ticked on its card: what a table's group puts on the vests. */
    selection: (id: number): GroupSelection | null => cards.get(id)?.selection() ?? null,
});

const list = ref<HTMLElement>();
const form = ref<HTMLFormElement>();
let disabled: number | null = null;
function disable(id: number, index: number) {
    disabled = index;
    emit('disable', id);
}
// The deactivated card takes the focus with it: it goes to the card that moved into its place.
watch(
    () => props.groups.length,
    async (length, before) => {
        const index = disabled;
        disabled = null;
        if (index === null || length >= before) return;
        await nextTick();
        if (document.activeElement && document.activeElement !== document.body && document.activeElement.isConnected) return;
        const cards = list.value?.querySelectorAll<HTMLElement>('[data-action="disable"]');
        (cards?.[Math.min(index, length - 1)] ?? form.value?.querySelector('input'))?.focus();
    },
);
</script>

<template>
    <div class="app-groups">
        <form ref="form" class="app-groups__new" novalidate @submit.prevent="create">
            <AppField
                v-model="newName"
                class="app-groups__name"
                :label="langText('drawers.group.newName')"
                maxlength="100"
                autocomplete="off"
                required
                :error="missing && !newName.trim() ? langText('drawers.group.nameRequired') : undefined"
            />
            <AppColorButton type="submit" color="success" icon="plus">{{ langText('drawers.group.create') }}</AppColorButton>
        </form>
        <p v-if="!groups.length" class="app-groups__empty">{{ langText('drawers.group.empty') }}</p>
        <ul v-else ref="list" class="app-groups__list">
            <li v-for="(group, index) in groups" :key="group.id">
                <AppGroupCard
                    :ref="(card) => setCard(group.id, card)"
                    :group="group"
                    :vests="vests"
                    :teams="teams"
                    @rename="(name) => emit('rename', group.id, name)"
                    @disable="disable(group.id, index)"
                    @load="(selection) => emit('loadPlayers', selection)"
                    @detail="emit('detail', group.id)"
                />
            </li>
        </ul>
    </div>
</template>
