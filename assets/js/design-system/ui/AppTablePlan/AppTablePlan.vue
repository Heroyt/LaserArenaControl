<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import type { PlanTable } from '../gameTypes';
import './AppTablePlan.css';

/**
 * The floor plan of the arena's tables, each at its place (a narrow panel lists them in the order of the plan). A tile
 * chooses the table; an occupied one can also be loaded on the vests or freed. State is shown by colour, sign and word.
 */
const props = defineProps<{ tables: readonly PlanTable[]; selected: number | null }>();
const emit = defineEmits<{ select: [id: number]; load: [id: number]; clean: [id: number] }>();

const sorted = computed(() => [...props.tables].sort((a, b) => a.grid.row - b.grid.row || a.grid.col - b.grid.col));
const columns = computed(() => Math.max(1, ...props.tables.map((table) => table.grid.col + table.grid.width - 1)));
const place = ({ grid }: PlanTable) => ({ '--col': grid.col, '--width': grid.width, '--row': grid.row, '--height': grid.height });

const plan = ref<HTMLElement>();
let cleaned: number | null = null;
function clean(id: number) {
    cleaned = id;
    emit('clean', id);
}
// A freed table loses its buttons with the focus on one: it goes to the table itself.
watch(
    () => props.tables,
    async (tables) => {
        if (cleaned === null || tables.find((table) => table.id === cleaned)?.groupId !== null) return;
        const id = cleaned;
        cleaned = null;
        await nextTick();
        if (document.activeElement && document.activeElement !== document.body && document.activeElement.isConnected) return;
        plan.value?.querySelector<HTMLElement>(`[data-table="${id}"] .app-table-plan__select`)?.focus();
    },
);
</script>

<template>
    <div ref="plan" class="app-table-plan">
        <p v-if="!tables.length" class="app-table-plan__empty">{{ langText('drawers.table.empty') }}</p>
        <ul v-else class="app-table-plan__grid" :style="{ '--columns': columns }" :aria-label="langText('drawers.table.plan')">
            <li
                v-for="table in sorted"
                :key="table.id"
                class="app-table-plan__table"
                :style="place(table)"
                :data-table="table.id"
                :data-occupied="table.groupId !== null || undefined"
                :data-selected="selected === table.id || undefined"
            >
                <button type="button" class="app-table-plan__select" :aria-pressed="selected === table.id" @click="emit('select', table.id)">
                    <i v-if="selected === table.id" class="fa-solid fa-check" aria-hidden="true"></i>
                    <span class="app-table-plan__name">{{ table.name }}</span>
                    <span v-if="table.groupId !== null" class="app-table-plan__state">
                        <i class="fa-solid fa-user-group" aria-hidden="true"></i>
                        {{ langText('drawers.table.occupied') }}
                    </span>
                </button>
                <div v-if="table.groupId !== null" class="app-table-plan__actions">
                    <AppColorButton
                        color="danger"
                        icon="soap"
                        data-action="clean"
                        :label="`${langText('drawers.table.clean')}: ${table.name}`"
                        @click="clean(table.id)"
                    />
                    <AppColorButton
                        color="primary"
                        icon="upload"
                        data-action="load"
                        :label="`${langText('drawers.table.load')}: ${table.name}`"
                        @click="emit('load', table.id)"
                    />
                </div>
            </li>
        </ul>
    </div>
</template>
