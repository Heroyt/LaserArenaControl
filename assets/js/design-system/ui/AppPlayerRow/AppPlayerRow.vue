<script setup lang="ts">
import { computed, useId } from 'vue';
import { langText } from '../../../copy';
import AppBubble from '../AppBubble/AppBubble.vue';
import AppPlayerName from '../AppPlayerName/AppPlayerName.vue';
import AppTeamPicker from '../AppTeamPicker/AppTeamPicker.vue';
import AppVestNumber from '../AppVestNumber/AppVestNumber.vue';
import type { PackSign, PlayerEntry, PlayerRecord, SkillLevel, TeamDef, TeamKey, Vest } from '../gameTypes';
import { installTooltips } from '../tooltips';
import './AppPlayerRow.css';

/**
 * One vest of the new game page: number, move handle, player's name, search, team, birthday, VIP, skill and clear.
 * Presentational: the page owns the form; `update` carries the changed fields of the player, also those of the name field's
 * shortcuts. Dragging and the keyboard way of moving a player are the list's (`AppVestList`); the row only passes its handle's events.
 */
const props = withDefaults(
    defineProps<{
        vest: Pick<Vest, 'num' | 'type' | 'status' | 'info'>;
        player: PlayerEntry;
        teams: TeamDef[];
        allowed?: TeamKey[];
        /** A mode without teams. */
        solo?: boolean;
        maxSkill?: 3 | 6;
        hideVip?: boolean;
        pack?: PackSign;
        /** Shown in a bubble above the team picker. */
        error?: string;
        /** `warning` tells without blocking the load. */
        errorTone?: 'danger' | 'warning';
        /** Where the message stands: a bubble over the row above, or a line under the row, which covers nothing. */
        errorPlace?: 'bubble' | 'line';
        /** Players with the same colour have their results merged. */
        linkColor?: string;
        /** The number of the player's link group, where there is more than one: the groups do not differ by colour alone. */
        linkGroup?: number;
        /** The row is where a dragged player would land. */
        target?: boolean;
        /** The row's player is picked up to be moved. */
        grabbed?: boolean;
        /** Registered players offered under the name. */
        suggestions?: PlayerRecord[];
        /** The name's place in the Tab order (today: the vest number). */
        nameTabindex?: number;
    }>(),
    {
        allowed: undefined,
        maxSkill: 3,
        pack: undefined,
        error: undefined,
        errorTone: 'danger',
        errorPlace: undefined,
        linkColor: undefined,
        linkGroup: undefined,
        suggestions: () => [],
        nameTabindex: undefined,
    },
);
const emit = defineEmits<{
    /** A control of this row only. */
    update: [patch: Partial<PlayerEntry>];
    /** ↑ and ↓, and Ctrl+1 to 9, in the name: the form applies them to everybody linked with the row. */
    stepSkill: [step: 1 | -1];
    assignTeam: [team: TeamKey];
    search: [];
    clear: [];
    openStatus: [];
    openPack: [];
    query: [text: string];
    pickPlayer: [suggestion: PlayerRecord];
    movePointerdown: [event: PointerEvent];
    moveKeydown: [event: KeyboardEvent];
    moveBlur: [];
}>();

const errorId = useId();
/** The handle shows the sign of merged results, so its name says it too, with the group's number that it shows. */
function moveLabel() {
    const move = langText('game.row.move');
    if (!props.linkColor) return move;
    const linked = langText('game.row.linked');
    return `${move}. ${linked}${props.linkGroup ? ` ${props.linkGroup}` : ''}`;
}
/** Several warnings one below another must not cover each other: they are lines; a blocking error is today's bubble. */
const line = computed(() => (props.errorPlace ?? (props.errorTone === 'warning' ? 'line' : 'bubble')) === 'line');
const team = computed(() => props.teams.find((item) => item.key === props.player.team));
const why = computed(() => (props.pack?.severity === 'bad' ? props.pack.reasons[0] : undefined));
function vestName() {
    const vest = String(props.vest.num);
    return props.vest.type === 'gun' ? langText('game.row.groupGun', { vest }) : langText('game.row.group', { vest });
}
/** A click on the stars: one more, one after the maximum. */
const nextSkill = () => emit('update', { skill: ((props.player.skill % props.maxSkill) + 1) as SkillLevel });
/** Ctrl+1 to 9 in the name: the team at that place of the colour list, when the mode has it. */
function teamAt(position: number) {
    const picked = props.teams[position - 1];
    if (!props.solo && picked && (props.allowed?.includes(picked.key) ?? true)) emit('assignTeam', picked.key);
}

installTooltips();
</script>

<template>
    <div
        class="app-player-row"
        role="group"
        :aria-label="vestName()"
        :data-target="target || undefined"
        :data-grabbed="grabbed || undefined"
        :data-notice="why || (line && error) ? true : undefined"
    >
        <div class="app-player-row__line" data-picker-bounds>
            <AppVestNumber
                :vest="vest"
                :team="solo ? undefined : team"
                :pack="pack"
                @open-status="emit('openStatus')"
                @open-pack="emit('openPack')"
            />
            <button
                type="button"
                class="app-player-row__move"
                :aria-label="moveLabel()"
                :data-tooltip="moveLabel()"
                :aria-pressed="!!grabbed"
                @pointerdown="emit('movePointerdown', $event)"
                @keydown="emit('moveKeydown', $event)"
                @keyup.enter.stop.prevent
                @keyup.space.stop.prevent
                @blur="emit('moveBlur')"
                @contextmenu.prevent
            >
                <!-- The sign of merged results, on the handle: it covers neither the vest nor its number, on any team's colour. -->
                <span
                    v-if="linkColor"
                    class="app-player-row__link"
                    :style="{ '--link-color': linkColor }"
                    :data-tooltip="langText('setup.linkedHint')"
                    aria-hidden="true"
                >
                    <i class="fa-solid fa-link"></i>
                    <span v-if="linkGroup" class="app-player-row__link-group">{{ linkGroup }}</span>
                </span>
                <i class="fa-solid fa-grip-lines" aria-hidden="true"></i>
            </button>
            <AppPlayerName
                class="app-player-row__name"
                :model-value="player.name"
                :suggestions="suggestions"
                :registered="player.registered"
                :label="langText('game.row.name', { vest: String(vest.num) })"
                :invalid="!!error && errorTone === 'danger'"
                :described-by="error ? errorId : undefined"
                :tabindex="nameTabindex"
                @update:model-value="emit('update', { name: $event })"
                @query="emit('query', $event)"
                @pick="emit('pickPlayer', $event)"
                @skill="emit('stepSkill', $event)"
                @team="teamAt"
                @toggle-vip="!hideVip && emit('update', { vip: !player.vip })"
                @clear="emit('clear')"
            />
            <button
                type="button"
                class="app-player-row__search"
                :aria-label="langText('game.row.search')"
                :data-tooltip="langText('game.row.search')"
                @click="emit('search')"
            >
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            </button>
            <AppTeamPicker
                v-if="!solo"
                class="app-player-row__teams"
                :teams="teams"
                :allowed="allowed"
                :model-value="player.team"
                @update:model-value="emit('update', { team: $event })"
            />
            <button
                type="button"
                class="app-player-row__birthday"
                :aria-pressed="player.birthday"
                :aria-label="langText('game.row.birthday')"
                :data-tooltip="langText('game.row.birthday')"
                @click="emit('update', { birthday: !player.birthday })"
            >
                <span class="app-player-row__cake" aria-hidden="true"></span>
            </button>
            <button
                v-if="!hideVip"
                type="button"
                class="app-player-row__vip"
                :aria-pressed="player.vip"
                @click="emit('update', { vip: !player.vip })"
            >
                {{ langText('game.row.vip') }}
            </button>
            <button
                type="button"
                class="app-player-row__skill"
                :data-skill="player.skill"
                :aria-label="langText('game.row.skill', { level: String(player.skill) })"
                :data-tooltip="langText('game.row.skillHint')"
                @click="nextSkill"
            >
                <span class="app-player-row__stars" aria-hidden="true"></span>
            </button>
            <button
                type="button"
                class="app-player-row__clear"
                :aria-label="langText('game.row.clear')"
                :data-tooltip="langText('game.row.clear')"
                @click="emit('clear')"
            >
                <i class="fa-solid fa-trash" aria-hidden="true"></i>
            </button>
        </div>
        <p v-if="why" class="app-player-row__why">
            <strong>{{ why.text }}</strong> {{ why.hint }}
        </p>
        <!-- Live regions stay in the page, so that a message is announced when it appears. -->
        <div v-if="line" :id="errorId" class="app-player-row__warning" :data-tone="errorTone" role="status">
            <p v-if="error">{{ error }}</p>
        </div>
        <AppBubble v-else :id="errorId" class="app-player-row__bubble" :message="error" :tone="errorTone" />
    </div>
</template>
