<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import type { PackSign, TeamDef, Vest } from '../gameTypes';
import { installTooltips } from '../tooltips';
import './AppVestNumber.css';

/**
 * The number cell of a vest: vest or gun, its number on the team's colour, the staff's marker (playable, broken) and the battery pack's sign.
 * The number opens the vest's status, the sign its reasons.
 */
const props = defineProps<{
    vest: Pick<Vest, 'num' | 'type' | 'status' | 'info'>;
    team?: TeamDef;
    pack?: PackSign;
}>();
defineEmits<{ openStatus: []; openPack: [] }>();

const name = computed(() => {
    const vest = String(props.vest.num);
    const base = props.vest.type === 'gun' ? langText('game.row.gun', { vest }) : langText('game.row.vest', { vest });
    if (props.vest.status === 'ok') return base;
    const status = props.vest.status === 'broken' ? langText('game.row.broken') : langText('game.row.playable');
    return [`${base}: ${status}`, props.vest.info].filter(Boolean).join(', ');
});

installTooltips();
</script>

<template>
    <div
        class="app-vest-number"
        :data-sign="pack?.severity"
        :data-team="team?.key"
        :data-both="(pack && vest.status !== 'ok') || undefined"
        :style="team ? { '--team-color': team.color, '--team-text': team.textColor } : undefined"
    >
        <button
            type="button"
            class="app-vest-number__button"
            :aria-label="name"
            :data-tooltip="vest.status === 'ok' ? undefined : vest.info || undefined"
            @click="$emit('openStatus')"
        >
            <span class="app-vest-number__icon" :data-type="vest.type" aria-hidden="true"></span>
            <span class="app-vest-number__num">{{ vest.num }}</span>
            <span v-if="vest.status !== 'ok'" class="app-vest-number__marker" :data-status="vest.status" aria-hidden="true">
                <i class="fa-solid" :class="vest.status === 'broken' ? 'fa-circle-xmark' : 'fa-triangle-exclamation'"></i>
            </span>
        </button>
        <button
            v-if="pack"
            type="button"
            class="app-vest-number__sign"
            :aria-label="`${langText('game.row.pack', { vest: String(vest.num) })}: ${pack.label}`"
            :data-tooltip="pack.label"
            @click="$emit('openPack')"
        >
            <i
                class="fa-solid"
                :class="!pack.battery ? 'fa-triangle-exclamation' : pack.severity === 'bad' ? 'fa-battery-empty' : 'fa-battery-quarter'"
                aria-hidden="true"
            ></i>
        </button>
    </div>
</template>
