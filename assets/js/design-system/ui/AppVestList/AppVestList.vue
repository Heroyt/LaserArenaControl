<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { langText } from '../../../copy';
import { announce } from '../announce';
import AppPackReasons from '../AppPackReasons/AppPackReasons.vue';
import AppPlayerRow from '../AppPlayerRow/AppPlayerRow.vue';
import AppPopover from '../AppPopover/AppPopover.vue';
import AppVestStatus from '../AppVestStatus/AppVestStatus.vue';
import type { PackSign, PlayerEntry, PlayerSuggestion, TeamDef, TeamKey, Vest } from '../gameTypes';
import './AppVestList.css';
import { useSwapDrag } from './useSwapDrag';

/** What a row's bubble says. `missing-team` only warns: the game loads without the player. */
export type VestRowError = 'missing-team' | 'no-players' | 'one-team';
type ListVest = Pick<Vest, 'num' | 'type' | 'status' | 'info'>;

/**
 * The vest column of the new game page: a row per vest, the popovers of the vest's status and of its battery pack (one at a time) and
 * moving a player to another vest, which swaps the two. By the pointer: drag the handle. By the keyboard: Space or Enter on the handle
 * picks the player up, the arrows choose the vest, Space or Enter swaps, Esc (or leaving the handle) puts it back.
 * Presentational: every change is only emitted.
 */
const props = withDefaults(
    defineProps<{
        vests: ListVest[];
        /** By vest number; a vest without an entry is empty. */
        players: Record<number, PlayerEntry | undefined>;
        teams: TeamDef[];
        allowed?: TeamKey[];
        solo?: boolean;
        maxSkill?: 3 | 6;
        hideVip?: boolean;
        /** Link colour by vest number: players of one colour have their results merged. */
        links?: Record<number, string | undefined>;
        packs?: Record<number, PackSign | undefined>;
        errors?: Record<number, VestRowError | undefined>;
        /** Registered players offered at one vest's name. */
        suggestions?: { vest: number; players: PlayerSuggestion[] } | null;
        /** The page of all battery packs. */
        packsUrl?: string;
    }>(),
    {
        allowed: undefined,
        maxSkill: 3,
        links: () => ({}),
        packs: () => ({}),
        errors: () => ({}),
        suggestions: null,
        packsUrl: '',
    },
);
const emit = defineEmits<{
    update: [vest: number, patch: Partial<PlayerEntry>];
    clear: [vest: number];
    swap: [from: number, to: number];
    search: [vest: number];
    query: [vest: number, text: string];
    pick: [vest: number, suggestion: PlayerSuggestion];
    vestStatus: [vest: number, value: { status: Vest['status']; info: string }];
    charged: [vest: number];
}>();

const EMPTY: PlayerEntry = { name: '', team: null, skill: 1, vip: false, birthday: false, registered: false };
const messages: Record<VestRowError, () => string> = {
    'missing-team': () => langText('setup.error.missingTeam'),
    'no-players': () => langText('setup.error.noPlayers'),
    'one-team': () => langText('setup.error.oneTeam'),
};

const list = useTemplateRef<HTMLOListElement>('list');
const { drag, press, grab, aim, drop, cancel } = useSwapDrag(list, (from, to) => emit('swap', from, to));

const linkGroups = computed(() => {
    const colors = [...new Set(props.vests.map((vest) => props.links[vest.num]).filter((color) => color !== undefined))];
    return colors.length > 1 ? colors : [];
});
const linkGroup = (num: number) => linkGroups.value.indexOf(props.links[num]!) + 1 || undefined;

const describe = (num: number) => {
    const name = props.players[num]?.name.trim();
    return name ? `${num} (${name})` : String(num);
};

function onHandleKeydown(num: number, event: KeyboardEvent) {
    const state = drag.value;
    const choose = event.key === 'Enter' || event.key === ' ';
    if (state?.by !== 'key') {
        if (!choose || event.repeat) return;
        grab(num);
        announce(langText('setup.move.grabbed', { vest: describe(num) }));
    } else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
        const at = props.vests.findIndex((vest) => vest.num === state.to);
        const next = props.vests[at + (event.key === 'ArrowUp' ? -1 : 1)];
        if (next) {
            aim(next.num);
            announce(langText('setup.move.target', { vest: describe(next.num) }));
            list.value?.querySelector(`[data-vest="${next.num}"]`)?.scrollIntoView({ block: 'nearest' });
        }
    } else if (choose) {
        const to = state.to;
        announce(
            to === null || to === state.from
                ? langText('setup.move.cancelled')
                : langText('setup.move.done', { from: String(state.from), to: String(to) }),
        );
        drop();
    } else if (event.key === 'Escape') {
        cancel();
        announce(langText('setup.move.cancelled'));
    } else return;
    // The page's shortcuts (Enter and Space load the game) must not see these.
    event.preventDefault();
    event.stopPropagation();
}

function onHandleBlur(num: number) {
    if (drag.value?.by === 'key' && drag.value.from === num) cancel();
}

/** The popover in front: one at a time. */
const panel = ref<{ kind: 'status' | 'pack'; vest: number } | null>(null);
const anchor = ref<HTMLElement | null>(null);
function toggle(kind: 'status' | 'pack', vest: number) {
    if (panel.value?.kind === kind && panel.value.vest === vest) {
        panel.value = null;
        return;
    }
    const part = kind === 'status' ? '.app-vest-number__button' : '.app-vest-number__sign';
    anchor.value = list.value?.querySelector<HTMLElement>(`[data-vest="${vest}"] ${part}`) ?? null;
    panel.value = { kind, vest };
}
const panelVest = computed(() => props.vests.find((vest) => vest.num === panel.value?.vest));
const panelSign = computed(() => (panel.value?.kind === 'pack' ? props.packs[panel.value.vest] : undefined));
const panelName = computed(() => {
    const vest = panelVest.value;
    if (!vest) return '';
    return vest.type === 'gun' ? langText('game.row.gun', { vest: String(vest.num) }) : langText('game.row.vest', { vest: String(vest.num) });
});

function charged(vest: number) {
    panel.value = null;
    emit('charged', vest);
}
</script>

<template>
    <div class="app-vest-list" :data-dragging="drag?.by">
        <ol ref="list" class="app-vest-list__rows" :aria-label="langText('setup.vests')">
            <li v-for="vest in vests" :key="vest.num" class="app-vest-list__item" :data-vest="vest.num">
                <AppPlayerRow
                    :style="drag?.from === vest.num && drag.offset ? { translate: `0 ${drag.offset}px` } : undefined"
                    :vest="vest"
                    :player="players[vest.num] ?? EMPTY"
                    :teams="teams"
                    :allowed="allowed"
                    :solo="solo"
                    :max-skill="maxSkill"
                    :hide-vip="hideVip"
                    :pack="vest.status === 'broken' ? undefined : packs[vest.num]"
                    :error="errors[vest.num] ? messages[errors[vest.num]!]() : undefined"
                    :error-tone="errors[vest.num] === 'missing-team' ? 'warning' : 'danger'"
                    :link-color="links[vest.num]"
                    :link-group="linkGroup(vest.num)"
                    :grabbed="drag?.from === vest.num"
                    :target="!!drag && drag.to === vest.num && drag.from !== vest.num"
                    :suggestions="suggestions?.vest === vest.num ? suggestions.players : undefined"
                    :name-tabindex="vest.num"
                    @update="emit('update', vest.num, $event)"
                    @clear="emit('clear', vest.num)"
                    @search="emit('search', vest.num)"
                    @query="emit('query', vest.num, $event)"
                    @pick="emit('pick', vest.num, $event)"
                    @open-status="toggle('status', vest.num)"
                    @open-pack="toggle('pack', vest.num)"
                    @move-pointerdown="press(vest.num, $event)"
                    @move-keydown="onHandleKeydown(vest.num, $event)"
                    @move-blur="onHandleBlur(vest.num)"
                />
            </li>
        </ol>
        <p v-if="drag?.by === 'key'" class="app-vest-list__hint" aria-hidden="true">{{ langText('setup.move.hint') }}</p>

        <AppPopover
            :open="panel?.kind === 'status' && !!panelVest"
            :anchor="anchor"
            :label="panelName"
            :title="langText('setup.vest.title')"
            side="right"
            dim
            @update:open="!$event && (panel = null)"
        >
            <AppVestStatus
                v-if="panelVest"
                :key="panelVest.num"
                :status="panelVest.status"
                :info="panelVest.info"
                @change="emit('vestStatus', panelVest.num, $event)"
            />
        </AppPopover>
        <AppPopover :open="!!panelSign" :anchor="anchor" :label="panelSign?.label ?? ''" side="right" @update:open="!$event && (panel = null)">
            <AppPackReasons v-if="panelSign" :sign="panelSign" :overview-url="packsUrl" @charged="charged(panel!.vest)" />
        </AppPopover>
    </div>
</template>
