<script setup lang="ts">
import { useId, useTemplateRef } from 'vue';
import { useResize } from '../../../composables/useResize';
import { langText } from '../../../copy';
import AppBadge from '../AppBadge/AppBadge.vue';
import AppBattery from '../AppBattery/AppBattery.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppSelect from '../AppSelect/AppSelect.vue';
import './AppPackTable.css';
import type { PackRow } from './types';

/**
 * The packs of one system, worst first: a table, and a card per pack on a narrow screen (a tablet held upright).
 * Without battery readings (`levels`) or contacts their columns are left out.
 */
defineProps<{ rows: PackRow[]; levels?: boolean; contacts?: boolean }>();

// How high the column names are (none where the rows are cards), for the focus to scroll past them. The box is watched, not
// the row group, whose own size the browser does not report.
const box = useTemplateRef('box');
const head = useTemplateRef('head');
useResize(box, (element) => element.style.setProperty('--_head-size', `${head.value!.getBoundingClientRect().height}px`));
const emit = defineEmits<{ manual: [id: number, status: PackRow['status']]; charged: [id: number]; repair: [id: number] }>();

const id = useId();
const quiet = (row: PackRow) => row.severity === 'ok' && row.lost === 0 && row.dropouts === 0 && row.repair === null;
// Literal keys only: the production build compiles them.
const statuses = () => [
    { value: 'ok', label: langText('packs.manual.ok') },
    { value: 'playable', label: langText('packs.manual.playable') },
    { value: 'broken', label: langText('packs.manual.broken') },
];
</script>

<template>
    <div ref="box" class="app-pack-table">
        <table class="app-pack-table__table" :aria-label="langText('packs.title')">
            <thead ref="head">
                <tr>
                    <th scope="col">{{ langText('packs.column.vest') }}</th>
                    <th scope="col">{{ langText('packs.column.state') }}</th>
                    <th scope="col" v-if="levels">{{ langText('packs.column.battery') }}</th>
                    <th scope="col">{{ langText('packs.column.lost') }}</th>
                    <th scope="col">{{ langText('packs.column.dropouts') }}</th>
                    <th scope="col" v-if="contacts">{{ langText('packs.column.lastContact') }}</th>
                    <th scope="col">{{ langText('packs.column.service') }}</th>
                    <th scope="col">
                        <span class="visually-hidden">{{ langText('packs.column.actions') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.id" :data-severity="row.severity" :data-quiet="quiet(row) || undefined">
                    <th :id="`${id}-${row.id}`" scope="row" class="app-pack-table__num">
                        <span class="app-pack-table__icon" :data-type="row.type" aria-hidden="true"></span>
                        <span class="visually-hidden">{{ row.type === 'gun' ? langText('packs.gun') : langText('packs.vest') }}</span>
                        {{ row.num }}
                    </th>
                    <td class="app-pack-table__state">
                        <AppBadge :tone="row.severity">
                            {{ row.severity === 'playable' ? langText('packs.manual.playable') : row.severityLabel }}
                        </AppBadge>
                        <template v-for="reason in row.reasons" :key="reason.text">
                            <div class="app-pack-table__reason">{{ reason.text }}</div>
                            <div class="app-pack-table__muted">{{ reason.hint }}</div>
                        </template>
                        <!-- After the pack's own findings: they lead. -->
                        <div v-if="row.status === 'playable'" class="app-pack-table__reason">{{ langText('packs.playableReason') }}</div>
                        <div v-if="row.status !== 'ok'" class="app-pack-table__small">{{ row.info }}</div>
                    </td>
                    <td v-if="levels">
                        <span class="app-pack-table__label">{{ langText('packs.column.battery') }}</span>
                        <span v-if="row.level === null" class="app-pack-table__muted">–</span>
                        <AppBattery v-else :level="row.level" :empty="row.empty" :history="row.history" />
                    </td>
                    <td>
                        <span class="app-pack-table__label">{{ langText('packs.column.lost') }}</span>{{ row.lost || '–' }}
                    </td>
                    <td>
                        <span class="app-pack-table__label">{{ langText('packs.column.dropouts') }}</span>{{ row.dropouts || '–' }}
                    </td>
                    <td v-if="contacts" class="app-pack-table__small">
                        <span class="app-pack-table__label">{{ langText('packs.column.lastContact') }}</span>{{ row.lastContact ?? '–' }}
                    </td>
                    <td class="app-pack-table__small">
                        <template v-if="row.repair">
                            <div>{{ langText('packs.date.repaired', { date: row.repair.date }) }}</div>
                            <div v-if="row.repair.parts" class="app-pack-table__muted">{{ row.repair.parts }}</div>
                            <div v-if="row.repair.note" class="app-pack-table__note">{{ row.repair.note }}</div>
                        </template>
                        <span v-else-if="!row.service.length" class="app-pack-table__muted">–</span>
                        <div v-for="date in row.service" :key="date" class="app-pack-table__muted">{{ date }}</div>
                    </td>
                    <td class="app-pack-table__actions">
                        <div>
                            <AppSelect
                                :label="langText('packs.manual.label', { number: String(row.num) })"
                                hide-label
                                size="s"
                                :options="statuses()"
                                :model-value="row.status"
                                @update:model-value="emit('manual', row.id, $event as PackRow['status'])"
                            />
                            <AppColorButton
                                v-if="row.chargeable"
                                color="success"
                                outline
                                size="s"
                                icon="bolt"
                                :aria-describedby="`${id}-${row.id}`"
                                @click="emit('charged', row.id)"
                            >
                                {{ langText('packs.charged') }}
                            </AppColorButton>
                            <AppColorButton outline size="s" icon="wrench" :aria-describedby="`${id}-${row.id}`" @click="emit('repair', row.id)">{{
                                langText('packs.repaired')
                            }}</AppColorButton>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
