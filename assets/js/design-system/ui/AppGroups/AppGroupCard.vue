<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { langText } from '../../../copy';
import AppFold from '../AppCollapse/AppFold.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import type { GroupMember, GroupSelection, GroupSummary, GroupTeam, TeamDef } from '../gameTypes';
import './AppGroupCard.css';
import AppGroupRow from './AppGroupRow.vue';
import { groupSelection, teamTick, tickArrivals } from './selection';

/**
 * A group: its name (saved a second after the typing stops), its players or teams with their ticks, and the buttons for the
 * detail, loading the ticked players on the vests and deactivating.
 */
const props = defineProps<{ group: GroupSummary; vests: number; teams: readonly TeamDef[] }>();
const emit = defineEmits<{ rename: [name: string]; disable: []; load: [selection: GroupSelection]; detail: [] }>();

const id = useId();
const open = ref(false);
const view = ref<'players' | 'teams'>('players');
// The ticks, kept while the page lives; the players view and the teams view have their own, as today.
const chosenPlayers = shallowRef(tickArrivals(props.group.players, props.vests, new Map()));
watch(
    () => props.group.players,
    (players) => (chosenPlayers.value = tickArrivals(players, props.vests, chosenPlayers.value)),
);
const chosenTeam = shallowRef(new Set<string>());

const ticked = computed(() =>
    view.value === 'players'
        ? new Set(props.group.players.filter((member) => chosenPlayers.value.get(member.key)).map((member) => member.key))
        : chosenTeam.value,
);
const selection = computed(() => groupSelection(props.group, view.value, ticked.value));
const none = computed(() => selection.value.players.length === 0);
const tooMany = computed(() => selection.value.players.length > props.vests);
defineExpose({
    /** What the load button would put on the vests. */
    selection: () => selection.value,
});

function tickPlayer(member: GroupMember, on: boolean) {
    chosenPlayers.value = new Map(chosenPlayers.value).set(member.key, on);
}
function tickTeamRows(team: GroupTeam, members: readonly GroupMember[], on: boolean) {
    const next = new Set(chosenTeam.value);
    for (const member of members) {
        if (on) next.add(teamTick(team.key, member.key));
        else next.delete(teamTick(team.key, member.key));
    }
    chosenTeam.value = next;
}
const teamTicked = (team: GroupTeam) => team.players.filter((member) => chosenTeam.value.has(teamTick(team.key, member.key))).length;
const teamStyle = (color: number) => {
    const team = props.teams.find((item) => item.key === color);
    return team ? { '--team-color': team.color, '--team-text': team.textColor } : undefined;
};
const checked = (event: Event) => (event.target as HTMLInputElement).checked;

/** A second after the typing stops, as today; sooner when the field is left. An empty name is not saved. */
const draft = ref(props.group.name);
let timer: ReturnType<typeof setTimeout> | undefined;
function type(event: Event) {
    draft.value = (event.target as HTMLInputElement).value;
    clearTimeout(timer);
    timer = setTimeout(() => save(), 1000);
}
// What was sent since the field was entered: not sent again by the timer or on leaving. Coming back or Enter tries again,
// so a name the server did not take can be saved.
let sent: string | undefined;
function save(asked = false) {
    clearTimeout(timer);
    timer = undefined;
    const name = draft.value.trim();
    if (!name || name === props.group.name.trim() || (!asked && name === sent)) return;
    sent = name;
    emit('rename', name);
}
function leave() {
    save();
    if (!draft.value.trim()) draft.value = props.group.name;
}
watch(
    () => props.group.name,
    (name) => {
        if (timer === undefined) draft.value = name;
    },
);
onBeforeUnmount(() => {
    if (timer !== undefined) save();
});
</script>

<template>
    <article class="app-group-card" :aria-labelledby="`${id}-name`">
        <div class="app-group-card__head">
            <div class="app-group-card__name">
                <label :for="`${id}-name`">{{ langText('drawers.group.name') }}</label>
                <input
                    :id="`${id}-name`"
                    type="text"
                    maxlength="100"
                    autocomplete="off"
                    :value="draft"
                    @input="type"
                    @focus="sent = undefined"
                    @blur="leave"
                    @keydown.enter="save(true)"
                />
            </div>
            <div class="app-group-card__actions">
                <AppColorButton color="primary" icon="eye" data-action="detail" :label="langText('drawers.group.detail')" @click="emit('detail')" />
                <AppColorButton
                    color="info"
                    icon="user-group"
                    data-action="players"
                    :label="langText('drawers.group.players')"
                    :aria-expanded="open"
                    :aria-controls="`${id}-panel`"
                    @click="open = !open"
                />
                <AppColorButton
                    color="success"
                    icon="upload"
                    data-action="load"
                    :label="langText('drawers.group.load')"
                    :aria-disabled="none || undefined"
                    :aria-describedby="none || tooMany ? `${id}-hint` : undefined"
                    @click="none || emit('load', selection)"
                />
                <AppColorButton
                    color="danger"
                    icon="trash"
                    data-action="disable"
                    :label="langText('drawers.group.disable')"
                    @click="emit('disable')"
                />
            </div>
        </div>
        <p v-if="none && group.players.length" :id="`${id}-hint`" class="app-group-card__hint">{{ langText('drawers.group.pickPlayers') }}</p>
        <p v-else-if="tooMany" :id="`${id}-hint`" class="app-group-card__hint">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            {{ langText('drawers.group.tooMany', { count: String(selection.players.length), vests: String(vests) }) }}
        </p>
        <AppFold :id="`${id}-panel`" class="app-group-card__fold" :open="open" lazy>
            <div class="app-group-card__panel">
                <AppColorButton
                    class="app-group-card__switch"
                    color="info"
                    :icon="view === 'players' ? 'people-group' : 'person'"
                    @click="view = view === 'players' ? 'teams' : 'players'"
                >
                    {{ view === 'players' ? langText('drawers.group.showTeams') : langText('drawers.group.showPlayers') }}
                </AppColorButton>
                <div class="app-group-card__views">
                    <AppFold :open="view === 'players'" lazy>
                        <p v-if="!group.players.length" class="app-group-card__hint">{{ langText('drawers.group.noPlayers') }}</p>
                        <ol v-else class="app-group-card__list">
                            <li v-for="(member, at) in group.players" :key="member.key">
                                <AppGroupRow
                                    :member="member"
                                    :position="at + 1"
                                    :checked="chosenPlayers.get(member.key) ?? false"
                                    @tick="(on) => tickPlayer(member, on)"
                                />
                            </li>
                        </ol>
                    </AppFold>
                    <AppFold :open="view === 'teams'" lazy>
                        <p v-if="!group.teams.length" class="app-group-card__hint">{{ langText('drawers.group.noTeams') }}</p>
                        <ul v-else class="app-group-card__list">
                            <li v-for="team in group.teams" :key="team.key" class="app-group-card__team">
                                <label class="app-group-card__team-head" :style="teamStyle(team.color)">
                                    <input
                                        type="checkbox"
                                        :checked="teamTicked(team) === team.players.length && team.players.length > 0"
                                        :indeterminate.prop="teamTicked(team) > 0 && teamTicked(team) < team.players.length"
                                        :aria-label="langText('drawers.group.team', { team: team.name })"
                                        @change="tickTeamRows(team, team.players, checked($event))"
                                    />
                                    <span class="app-group-card__team-name">{{ team.name }}</span>
                                </label>
                                <ol class="app-group-card__list app-group-card__members">
                                    <li v-for="(member, at) in team.players" :key="member.key">
                                        <AppGroupRow
                                            :member="member"
                                            :position="at + 1"
                                            :checked="chosenTeam.has(teamTick(team.key, member.key))"
                                            @tick="(on) => tickTeamRows(team, [member], on)"
                                        />
                                    </li>
                                </ol>
                            </li>
                        </ul>
                    </AppFold>
                </div>
            </div>
        </AppFold>
    </article>
</template>
