<script setup lang="ts">
import { computed, useId } from 'vue';
import { langText } from '../../../copy';
import AppBubble from '../AppBubble/AppBubble.vue';
import AppPlayerName from '../AppPlayerName/AppPlayerName.vue';
import AppTeamPicker from '../AppTeamPicker/AppTeamPicker.vue';
import AppVestNumber from '../AppVestNumber/AppVestNumber.vue';
import type { PackSign, PlayerEntry, PlayerSuggestion, SkillLevel, TeamDef, TeamKey, Vest } from '../gameTypes';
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
        /** Players with the same colour have their results merged. */
        linkColor?: string;
        /** The number of the player's link group, where there is more than one: the groups do not differ by colour alone. */
        linkGroup?: number;
        /** The row is where a dragged player would land. */
        target?: boolean;
        /** The row's player is picked up to be moved. */
        grabbed?: boolean;
        /** Registered players offered under the name. */
        suggestions?: PlayerSuggestion[];
        /** The name's place in the Tab order (today: the vest number). */
        nameTabindex?: number;
    }>(),
    {
        allowed: undefined,
        maxSkill: 3,
        pack: undefined,
        error: undefined,
        errorTone: 'danger',
        linkColor: undefined,
        linkGroup: undefined,
        suggestions: () => [],
        nameTabindex: undefined,
    },
);
const emit = defineEmits<{
    update: [patch: Partial<PlayerEntry>];
    search: [];
    clear: [];
    openStatus: [];
    openPack: [];
    query: [text: string];
    pick: [suggestion: PlayerSuggestion];
    movePointerdown: [event: PointerEvent];
    moveKeydown: [event: KeyboardEvent];
    moveBlur: [];
}>();

const errorId = useId();
const team = computed(() => props.teams.find((item) => item.key === props.player.team));
const why = computed(() => (props.pack?.severity === 'bad' ? props.pack.reasons[0] : undefined));
const vestName = computed(() => {
    const vest = String(props.vest.num);
    return props.vest.type === 'gun' ? langText('game.row.groupGun', { vest }) : langText('game.row.group', { vest });
});
const stepSkill = (step: 1 | -1) =>
    emit('update', { skill: ((((props.player.skill - 1 + step) % props.maxSkill) + props.maxSkill) % props.maxSkill) + 1 } as {
        skill: SkillLevel;
    });
/** Ctrl+1 to 9 in the name: the team at that place of the colour list, when the mode has it. */
function teamAt(position: number) {
    const picked = props.teams[position - 1];
    if (!props.solo && picked && (props.allowed?.includes(picked.key) ?? true)) emit('update', { team: picked.key });
}
</script>

<template>
    <div
        class="app-player-row"
        role="group"
        :aria-label="vestName"
        :data-target="target || undefined"
        :data-grabbed="grabbed || undefined"
        :data-notice="why ? true : undefined"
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
                :aria-label="langText('game.row.move')"
                :title="langText('game.row.move')"
                :aria-pressed="!!grabbed"
                @pointerdown="emit('movePointerdown', $event)"
                @keydown="emit('moveKeydown', $event)"
                @blur="emit('moveBlur')"
                @contextmenu.prevent
            >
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
                @pick="emit('pick', $event)"
                @skill="stepSkill"
                @team="teamAt"
                @toggle-vip="!hideVip && emit('update', { vip: !player.vip })"
                @clear="emit('clear')"
            />
            <i
                v-if="linkColor"
                class="fa-solid fa-link app-player-row__link"
                :style="{ '--link-color': linkColor }"
                :title="langText('setup.linkedHint')"
                aria-hidden="true"
                ><span v-if="linkGroup" class="app-player-row__link-group">{{ linkGroup }}</span></i
            >
            <span v-if="linkColor" class="visually-hidden"
                >{{ langText('game.row.linked') }}<template v-if="linkGroup"> {{ linkGroup }}</template></span
            >
            <button
                type="button"
                class="app-player-row__search"
                :aria-label="langText('game.row.search')"
                :title="langText('game.row.search')"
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
                :title="langText('game.row.birthday')"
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
                :title="langText('game.row.skill', { level: String(player.skill) })"
                @click="stepSkill(1)"
            >
                <span class="app-player-row__stars" aria-hidden="true"></span>
            </button>
            <button
                type="button"
                class="app-player-row__clear"
                :aria-label="langText('game.row.clear')"
                :title="langText('game.row.clear')"
                @click="emit('clear')"
            >
                <i class="fa-solid fa-trash" aria-hidden="true"></i>
            </button>
        </div>
        <p v-if="why" class="app-player-row__why">
            <strong>{{ why.text }}</strong> {{ why.hint }}
        </p>
        <AppBubble :id="errorId" class="app-player-row__bubble" :message="error" :tone="errorTone" />
    </div>
</template>
