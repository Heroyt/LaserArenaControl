<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppTeamPicker from '../AppTeamPicker/AppTeamPicker.vue';
import AppVestNumber from '../AppVestNumber/AppVestNumber.vue';
import type { PackSign, PlayerEntry, SkillLevel, TeamDef, TeamKey, Vest } from '../gameTypes';
import './AppPlayerRow.css';

/**
 * One vest of the new game page: number, move handle, player's name, search, team, birthday, VIP, skill and clear.
 * Presentational: the page owns the form; `update` carries the changed fields of the player.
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
        /** Players with the same colour have their results merged. */
        linkColor?: string;
        /** The row is where a dragged player would land. */
        target?: boolean;
    }>(),
    { allowed: undefined, maxSkill: 3, pack: undefined, error: undefined, linkColor: undefined },
);
const emit = defineEmits<{ update: [patch: Partial<PlayerEntry>]; search: []; clear: []; openStatus: []; openPack: [] }>();

const team = computed(() => props.teams.find((item) => item.key === props.player.team));
const why = computed(() => (props.pack?.severity === 'bad' ? props.pack.reasons[0] : undefined));
const vestName = computed(() => {
    const vest = String(props.vest.num);
    return props.vest.type === 'gun' ? langText('game.row.groupGun', { vest }) : langText('game.row.group', { vest });
});
const nextSkill = () => emit('update', { skill: ((props.player.skill % props.maxSkill) + 1) as SkillLevel });
</script>

<template>
    <div class="app-player-row" role="group" :aria-label="vestName" :data-target="target || undefined" :data-notice="why ? true : undefined">
        <div class="app-player-row__line" data-picker-bounds>
            <AppVestNumber
                :vest="vest"
                :team="solo ? undefined : team"
                :pack="pack"
                @open-status="emit('openStatus')"
                @open-pack="emit('openPack')"
            />
            <button type="button" class="app-player-row__move" :aria-label="langText('game.row.move')" :title="langText('game.row.move')">
                <i class="fa-solid fa-grip-lines" aria-hidden="true"></i>
            </button>
            <input
                type="text"
                class="app-player-row__name"
                autocomplete="off"
                autocorrect="off"
                autocapitalize="none"
                spellcheck="false"
                maxlength="12"
                :data-registered="player.registered || undefined"
                :aria-label="langText('game.row.name', { vest: String(vest.num) })"
                :aria-invalid="error ? 'true' : undefined"
                :value="player.name"
                @input="emit('update', { name: ($event.target as HTMLInputElement).value })"
            />
            <i v-if="linkColor" class="fa-solid fa-link app-player-row__link" :style="{ '--link-color': linkColor }" aria-hidden="true"></i>
            <span v-if="linkColor" class="visually-hidden">{{ langText('game.row.linked') }}</span>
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
                @click="nextSkill"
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
        <p v-if="error" class="app-player-row__error" role="alert">{{ error }}</p>
    </div>
</template>
