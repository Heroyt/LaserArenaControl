<script setup lang="ts">
import { computed, shallowRef, useId, watch } from 'vue';
import { langText } from '../../../copy';
import { announce } from '../announce';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppModal from '../AppModal/AppModal.vue';
import AppSelect from '../AppSelect/AppSelect.vue';
import './AppGroupDetail.css';
import { formatCzk, summarize, type PaymentRow, type PriceGroup } from './payments';

/**
 * A group's players with their games and what they pay: choose players, mark them paid or not, set price categories.
 * The rows come from the page (`paymentRows()`); every change is only asked for, the page applies it (`markPaid()` and the
 * others of payments.ts), saves and hands the new rows back. The choice starts empty each time the dialog opens.
 */
const props = defineProps<{
    name: string;
    players: readonly PaymentRow[];
    /** The arena's active categories; empty: games are only counted. */
    priceGroups: readonly PriceGroup[];
    /** All categories, deleted ones too: a player may still carry one. */
    allPriceGroups: readonly PriceGroup[];
    /** The list is being sent to print. */
    printing?: boolean;
}>();
const emit = defineEmits<{
    setPriceGroup: [keys: string[], id: number];
    paid: [keys: string[]];
    cancelPaid: [keys: string[]];
    print: [];
    close: [];
}>();
const open = defineModel<boolean>('open', { default: false });

const id = useId();
const chosen = shallowRef(new Set<string>());
watch(open, (value) => value && (chosen.value = new Set()));

const priced = computed(() => props.priceGroups.length > 0);
const selected = computed(() => props.players.filter((player) => chosen.value.has(player.key)));
const all = computed(() => props.players.length > 0 && selected.value.length === props.players.length);
const summary = computed(() => summarize(selected.value, props.allPriceGroups, priced.value));

function choose(key: string, on: boolean) {
    const next = new Set(chosen.value);
    if (on) next.add(key);
    else next.delete(key);
    chosen.value = next;
}
const chooseAll = (on: boolean) => (chosen.value = new Set(on ? props.players.map((player) => player.key) : []));
// A tap anywhere on a row ticks it, except on a control of its own (today the price select ticked the row too).
function rowClick(event: MouseEvent, key: string) {
    if ((event.target as Element).closest('input, select, button, a, label')) return;
    choose(key, !chosen.value.has(key));
}

function settle(event: 'paid' | 'cancelPaid') {
    const keys = selected.value.map((player) => player.key);
    if (!keys.length) return;
    chosen.value = new Set();
    if (event === 'paid') emit('paid', keys);
    else emit('cancelPaid', keys);
}

const options = computed(() => props.priceGroups.map((group) => ({ value: group.id, label: group.name })));
/** The player's category when it was deleted: listed, but not offered to others. */
function optionsFor(player: PaymentRow) {
    if (player.priceGroupId === null || props.priceGroups.some((group) => group.id === player.priceGroupId)) return options.value;
    const gone = props.allPriceGroups.find((group) => group.id === player.priceGroupId);
    return gone ? [...options.value, { value: gone.id, label: gone.name, disabled: true }] : options.value;
}
// Read when the list of choices changes: "set all" shows its words until a category is picked, then again.
const setAllOptions = () => [{ value: 0, label: langText('payments.setAll'), disabled: true }, ...options.value];
function setAll(value: string | number | null) {
    if (value)
        emit(
            'setPriceGroup',
            props.players.map((player) => player.key),
            Number(value),
        );
}

// The total is said when it changes, not on opening.
watch(
    () => summary.value.totalCents,
    (total, before) => {
        if (open.value && total !== null && before !== null && selected.value.length) {
            announce(`${langText('payments.toPay')} ${formatCzk(total)}`);
        }
    },
);

const title = () => langText('payments.title', { name: props.name });
</script>

<template>
    <AppModal v-model:open="open" class="app-group-detail" size="xl" :title="title()" @close="emit('close')">
        <div class="app-group-detail__tools">
            <AppColorButton color="info" icon="print" :label="langText('payments.print')" :loading="printing" @click="emit('print')" />
        </div>
        <p v-if="!players.length" class="app-group-detail__empty">{{ langText('payments.empty') }}</p>
        <div v-else class="app-group-detail__wrap">
            <table class="app-group-detail__table" :data-priced="priced || undefined" :aria-label="title()">
                <thead>
                    <tr class="app-group-detail__heads">
                        <th scope="col">
                            <span class="visually-hidden">{{ langText('payments.selectAll') }}</span>
                        </th>
                        <th scope="col">{{ langText('payments.player') }}</th>
                        <th v-if="priced" scope="col">{{ langText('payments.priceGroup') }}</th>
                        <th scope="col" class="app-group-detail__counts">{{ langText('payments.counts') }}</th>
                    </tr>
                    <tr class="app-group-detail__all">
                        <td>
                            <label class="app-group-detail__tick">
                                <input
                                    type="checkbox"
                                    :checked="all"
                                    :aria-label="langText('payments.selectAll')"
                                    @change="chooseAll(($event.target as HTMLInputElement).checked)"
                                />
                                <span class="app-group-detail__tick-text" aria-hidden="true">{{ langText('payments.selectAll') }}</span>
                            </label>
                        </td>
                        <td></td>
                        <td v-if="priced">
                            <AppSelect
                                :label="langText('payments.setAll')"
                                hide-label
                                :options="setAllOptions()"
                                :model-value="0"
                                @update:model-value="setAll"
                            />
                        </td>
                        <td></td>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="player in players"
                        :key="player.key"
                        class="app-group-detail__row"
                        :data-settled="player.played === player.paid || undefined"
                        :data-chosen="chosen.has(player.key) || undefined"
                        @click="rowClick($event, player.key)"
                    >
                        <td>
                            <label class="app-group-detail__tick">
                                <input
                                    type="checkbox"
                                    :checked="chosen.has(player.key)"
                                    :aria-label="langText('payments.select', { name: player.name })"
                                    @change="choose(player.key, ($event.target as HTMLInputElement).checked)"
                                />
                            </label>
                        </td>
                        <th scope="row" class="app-group-detail__name">{{ player.name }}</th>
                        <td v-if="priced" class="app-group-detail__price">
                            <AppSelect
                                :label="langText('payments.priceOf', { name: player.name })"
                                hide-label
                                :options="optionsFor(player)"
                                :model-value="player.priceGroupId"
                                @update:model-value="(value) => value && emit('setPriceGroup', [player.key], Number(value))"
                            />
                        </td>
                        <td class="app-group-detail__counts">
                            <span v-if="player.played === player.paid" class="app-group-detail__settled">
                                <i class="fa-solid fa-check" aria-hidden="true"></i>
                                <span class="visually-hidden">{{ langText('payments.settled') }}</span>
                            </span>
                            {{ player.paid }}/{{ player.played }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <template #footer>
            <!-- Focusable: a long list of categories scrolls. -->
            <div :id="`${id}-total`" class="app-group-detail__total" tabindex="0" role="group" :aria-label="langText('payments.total')">
                <strong class="app-group-detail__total-title">{{ langText('payments.total') }}</strong>
                <ul>
                    <template v-if="summary.totalCents !== null">
                        <li v-for="line in summary.lines" :key="line.id">
                            <strong>{{ line.name }}:</strong>
                            <ul>
                                <li v-if="line.played !== line.unpaid">
                                    <strong>{{ langText('payments.played') }}</strong> {{ line.played }} ({{ formatCzk(line.playedCents) }})
                                </li>
                                <li>
                                    <strong>{{ langText('payments.unpaid') }}</strong> {{ line.unpaid }} ({{ formatCzk(line.unpaidCents) }})
                                </li>
                            </ul>
                        </li>
                        <li class="app-group-detail__to-pay">{{ langText('payments.toPay') }} {{ formatCzk(summary.totalCents) }}</li>
                    </template>
                    <template v-else>
                        <li v-if="summary.played !== summary.unpaid">
                            <strong>{{ langText('payments.played') }}</strong> {{ summary.played }}
                        </li>
                        <li>
                            <strong>{{ langText('payments.unpaid') }}</strong> {{ summary.unpaid }}
                        </li>
                    </template>
                </ul>
            </div>
            <AppColorButton
                color="success"
                icon="money-bill-1-wave"
                :aria-disabled="!selected.length || undefined"
                :aria-describedby="`${id}-total`"
                @click="settle('paid')"
            >
                {{ langText('payments.paid') }}
            </AppColorButton>
            <AppColorButton color="danger" icon="xmark" :aria-disabled="!selected.length || undefined" @click="settle('cancelPaid')">
                {{ langText('payments.cancel') }}
            </AppColorButton>
        </template>
    </AppModal>
</template>
