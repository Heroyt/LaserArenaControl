<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { langText } from '../../../copy';
import {
    gameKey,
    HIGHLIGHT_MS,
    liveWarnings,
    playerName,
    rankHighlight,
    scoreText,
    teamNumbersHidden,
    teamStandings,
} from '../../../includes/liveData';
import { clockSeconds, formatClock, type LivePlayer, type LiveSnapshot } from '../../../includes/liveFeed';
import { announce } from '../announce';
import AppFold from '../AppCollapse/AppFold.vue';
import type { TeamDef } from '../gameTypes';
import './AppLivePanel.css';

/**
 * The operator's card of the live game, bottom right: the agent's connection, the phase, the clock, the teams, the
 * ranking and how much of the feed was lost. Shown only for a system with an agent or a feed. It starts folded on every
 * screen, also during a game, and stays as the operator left it for as long as the page lives.
 * Keys pressed inside it are not the page's shortcuts.
 */
const props = defineProps<{
    agentState: 'online' | 'offline' | 'none' | 'failed';
    agentName?: string;
    snapshot: LiveSnapshot | null;
    teams: readonly TeamDef[];
}>();
const folded = defineModel<boolean>('folded', { default: true });

const id = useId();
const view = computed(() => props.snapshot?.view ?? null);
const visible = computed(() => !(props.agentState === 'none' && (props.snapshot?.lastSeq ?? null) === null));

// The clock runs on between the snapshots.
const now = ref(performance.now());
const clock = computed(() => (props.snapshot ? clockSeconds(props.snapshot, Math.max(now.value, props.snapshot.receivedAt)) : null));
const timer = setInterval(() => (now.value = performance.now()), 500);
onBeforeUnmount(() => clearInterval(timer));

const agentText = () =>
    props.agentState === 'online'
        ? langText('live.agent.online')
        : props.agentState === 'offline'
          ? langText('live.agent.offline')
          : props.agentState === 'failed'
            ? langText('live.agent.failed')
            : langText('live.agent.none');
const agentIcons = { online: 'fa-link', offline: 'fa-triangle-exclamation', failed: 'fa-triangle-exclamation', none: 'fa-ban' };
function phaseText(): string {
    const phase = view.value?.phase;
    if (phase === 'idle') return langText('live.phase.idle');
    if (phase === 'setup') return langText('live.phase.setup');
    if (phase === 'entry') return langText('live.phase.entry');
    if (phase === 'playing') return langText('live.phase.playing');
    if (phase === 'over') return langText('live.phase.over');
    if (phase === 'results') return langText('live.phase.results');
    return langText('live.phase.none');
}
watch(
    () => props.agentState,
    (state) => (state === 'offline' || state === 'failed') && announce(`${langText('live.title')}: ${agentText()}`),
);

// A finished or forgotten game is not "interrupted", only one on the screen.
const warnings = computed(() => liveWarnings(view.value?.shown ? view.value : null, false));
const standings = computed(() => teamStandings(view.value));
const numbersHidden = computed(() => teamNumbersHidden(view.value));
const players = computed(() => view.value?.players ?? []);
const teamStyle = (key: number) => {
    const team = props.teams.find((item) => item.key === key);
    return team ? { '--team-color': team.color, '--team-text': team.textColor } : undefined;
};

/** The rows lit by the last change, by vest. */
const lit = shallowRef(new Map<number, 'scored' | 'was-hit'>());
const lights = new Map<number, ReturnType<typeof setTimeout>>();
let seen = new Map<number, LivePlayer>();
let game = '';
watch(
    view,
    (next) => {
        const key = gameKey(next);
        if (key !== game) {
            game = key;
            seen = new Map();
            lit.value = new Map();
        }
        for (const player of next?.players ?? []) {
            const light = next?.hidden ? null : rankHighlight(seen.get(player.vest) ?? null, player, true);
            if (!light) continue;
            lit.value = new Map(lit.value).set(player.vest, light);
            clearTimeout(lights.get(player.vest));
            lights.set(
                player.vest,
                setTimeout(() => {
                    const rest = new Map(lit.value);
                    rest.delete(player.vest);
                    lit.value = rest;
                }, HIGHLIGHT_MS),
            );
        }
        seen = new Map((next?.players ?? []).map((player) => [player.vest, player]));
    },
    { immediate: true },
);
onBeforeUnmount(() => lights.forEach((light) => clearTimeout(light)));

const count = (value: number | null | undefined) => value ?? '–';
</script>

<template>
    <aside v-if="visible" class="app-live-panel" :aria-labelledby="`${id}-title`" @keydown.stop @keyup.stop>
        <h2 class="app-live-panel__header">
            <button type="button" class="app-live-panel__toggle" :aria-expanded="!folded" :aria-controls="`${id}-body`" @click="folded = !folded">
                <span :id="`${id}-title`" class="app-live-panel__title">{{ langText('live.title') }}</span>
                <span class="app-live-panel__agent" :data-state="agentState">
                    <i class="fa-solid" :class="agentIcons[agentState]" aria-hidden="true"></i>
                    {{ agentText() }}
                </span>
                <i class="fa-solid" :class="folded ? 'fa-angle-up' : 'fa-angle-down'" aria-hidden="true"></i>
            </button>
        </h2>
        <AppFold :open="!folded">
            <div :id="`${id}-body`" class="app-live-panel__body">
                <p v-if="agentName" class="app-live-panel__agent-name">{{ agentName }}</p>
                <div class="app-live-panel__now">
                    <span class="app-live-panel__phase" :data-phase="view?.phase ?? 'none'">{{ phaseText() }}</span>
                    <p v-if="clock" class="app-live-panel__clock">
                        <span>{{ clock.kind === 'remaining' ? langText('live.remaining') : langText('live.startsIn') }}</span>
                        <time>{{ formatClock(clock.seconds) }}</time>
                    </p>
                </div>
                <ul v-if="warnings.length" class="app-live-panel__warnings">
                    <li v-for="warning in warnings" :key="warning.kind" :data-kind="warning.kind">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <template v-if="warning.kind === 'incomplete'">{{ langText('live.incomplete', { since: warning.since }) }}</template>
                        <template v-else-if="warning.kind === 'interrupted'">{{ langText('live.interrupted') }}</template>
                        <template v-else>{{ langText('live.unscored') }}</template>
                    </li>
                </ul>
                <ul v-if="standings.length" class="app-live-panel__teams">
                    <li v-for="team in standings" :key="team.team" class="app-live-panel__team" :style="teamStyle(team.team)">
                        <span class="app-live-panel__team-name">{{ team.name }}</span>
                        <template v-if="!numbersHidden">
                            <span class="app-live-panel__team-score">{{
                                team.score !== null ? scoreText(team.score) : langText('live.teamHits', { count: String(team.hits) })
                            }}</span>
                            <span class="app-live-panel__team-bar" :style="{ '--share': team.share }" aria-hidden="true"></span>
                        </template>
                    </li>
                </ul>
                <div class="app-live-panel__columns" aria-hidden="true">
                    <span>{{ langText('live.hitsColumn') }}</span>
                    <span>{{ langText('live.deathsColumn') }}</span>
                    <span>{{ langText('live.scoreColumn') }}</span>
                </div>
                <p v-if="!players.length" class="app-live-panel__empty">{{ langText('live.noRanking') }}</p>
                <!-- A scrollable list is reachable by the keyboard. -->
                <TransitionGroup
                    v-else
                    tag="ol"
                    move-class="app-live-panel__moving"
                    class="app-live-panel__ranking"
                    tabindex="0"
                    :aria-label="langText('live.ranking')"
                >
                    <li v-for="(player, at) in players" :key="player.vest" class="app-live-panel__row" :data-lit="lit.get(player.vest)">
                        <span class="app-live-panel__position" :style="teamStyle(player.team)">{{ player.position ?? at + 1 }}</span>
                        <span class="app-live-panel__name">{{ playerName(player) }}</span>
                        <span
                            ><span class="visually-hidden">{{ langText('live.hitsColumn') }} </span>{{ player.hits }}</span
                        >
                        <span
                            ><span class="visually-hidden">{{ langText('live.deathsColumn') }} </span>{{ player.deaths }}</span
                        >
                        <span :data-negative="(player.score ?? 0) < 0 || undefined">
                            <span class="visually-hidden">{{ langText('live.scoreColumn') }} </span>{{ scoreText(player.score) || '–' }}
                        </span>
                    </li>
                </TransitionGroup>
                <p class="app-live-panel__approx">{{ langText('live.approx') }}</p>
                <dl class="app-live-panel__counts">
                    <dt>{{ langText('live.hitCount') }}</dt>
                    <dd data-count="hits">{{ count(view?.hits) }}</dd>
                    <dt :title="langText('live.lostHint')" :data-bad="(snapshot?.lostEvents ?? 0) > 0 || undefined">{{ langText('live.lost') }}</dt>
                    <dd data-count="lost" :data-bad="(snapshot?.lostEvents ?? 0) > 0 || undefined">{{ count(snapshot?.lostEvents) }}</dd>
                    <dt :title="langText('live.droppedHint')" :data-bad="(snapshot?.dropped ?? 0) > 0 || undefined">
                        {{ langText('live.dropped') }}
                    </dt>
                    <dd data-count="dropped" :data-bad="(snapshot?.dropped ?? 0) > 0 || undefined">{{ count(snapshot?.dropped) }}</dd>
                    <dt :title="langText('live.mergedHint')">{{ langText('live.merged') }}</dt>
                    <dd data-count="merged">{{ count(snapshot?.merged) }}</dd>
                </dl>
            </div>
        </AppFold>
    </aside>
</template>
