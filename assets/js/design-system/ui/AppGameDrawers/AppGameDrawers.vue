<script setup lang="ts">
import { reactive, watch } from 'vue';
import { langText } from '../../../copy';
import AppDrawer from '../AppDrawer/AppDrawer.vue';
import AppDrawerTab from '../AppDrawerTab/AppDrawerTab.vue';
import type { DrawerId } from '../gameTypes';
import './AppGameDrawers.css';

/**
 * The side panels of the new game page with their coloured tabs on the right edge of the screen, one panel open at a time.
 * The open panel carries its own tab on its edge, at the same place (the other tabs are behind the panel, as today).
 */
const props = defineProps<{ drawers: readonly DrawerId[]; eager?: readonly DrawerId[] }>();
const open = defineModel<DrawerId | null>('open', { default: null });

// A drawer's content is rendered when it is first opened and stays; `eager` ones are there from the start.
const seen = reactive(new Set<DrawerId>(props.eager));
watch(open, (id) => id && seen.add(id), { immediate: true });
defineSlots<Partial<Record<DrawerId, () => unknown>>>();

const tabs = {
    prepared: { icon: 'clipboard-list', color: 'danger', size: 's' },
    groups: { icon: 'people-group', color: 'primary', size: 'm' },
    tables: { icon: 'chair', color: 'purple', size: 'l' },
} as const;

/** The tab's word and the panel's heading, asked for while rendering: in the page's language. */
function texts(id: DrawerId): { label: string; title: string } {
    if (id === 'prepared') return { label: langText('drawers.prepared'), title: langText('drawers.game.title') };
    const label = id === 'groups' ? langText('drawers.groups') : langText('drawers.tables');
    return { label, title: label };
}

// A panel closing late (its `close` event comes a task after) must not close the one opened meanwhile.
function setOpen(id: DrawerId, value: boolean) {
    if (value) open.value = id;
    else if (open.value === id) open.value = null;
}
</script>

<template>
    <div class="app-game-drawers">
        <div class="app-game-drawers__dock">
            <AppDrawerTab
                v-for="id in props.drawers"
                :key="id"
                :label="texts(id).label"
                :icon="tabs[id].icon"
                :color="tabs[id].color"
                aria-haspopup="dialog"
                :aria-expanded="open === id"
                :data-drawer="id"
                @click="setOpen(id, true)"
            />
        </div>
        <AppDrawer
            v-for="id in props.drawers"
            :key="id"
            :open="open === id"
            :title="texts(id).title"
            :size="tabs[id].size"
            :data-drawer="id"
            @update:open="(value: boolean) => setOpen(id, value)"
        >
            <slot v-if="seen.has(id)" :name="id" />
            <template #edge>
                <div class="app-game-drawers__edge">
                    <AppDrawerTab
                        v-for="tab in props.drawers"
                        :key="tab"
                        :class="{ 'app-game-drawers__behind': tab !== id }"
                        :disabled="tab !== id"
                        :label="texts(tab).label"
                        :icon="tabs[tab].icon"
                        :color="tabs[tab].color"
                        aria-expanded="true"
                        @click="setOpen(id, false)"
                    />
                </div>
            </template>
        </AppDrawer>
    </div>
</template>
