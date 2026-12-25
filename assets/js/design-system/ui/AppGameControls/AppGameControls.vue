<script setup lang="ts">
import { computed } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import type { ConsoleStatus } from '../gameTypes';
import './AppGameControls.css';

/** Load, start, stop and prepare a game. Which of them work follows the console's status, as on today's page. */
const props = withDefaults(
    defineProps<{
        /** Null until the console answers: nothing but preparing works then. */
        status: ConsoleStatus | null;
        /** The console takes commands. */
        controlEnabled?: boolean;
        /** Feature of prepared games. */
        preparedEnabled?: boolean;
        /** The command being sent. */
        busy?: 'load' | 'start' | 'stop';
    }>(),
    { controlEnabled: true, preparedEnabled: true, busy: undefined },
);
const emit = defineEmits<{ load: []; start: []; stop: []; prepare: [] }>();

const canSetUp = computed(() => (props.status === 'STANDBY' || props.status === 'ARMED') && !props.busy);
const canStop = computed(() => (props.status === 'ARMED' || props.status === 'PLAYING') && !props.busy);
</script>

<template>
    <div class="app-game-controls" role="group" :aria-label="langText('game.control.label')">
        <template v-if="controlEnabled">
            <AppColorButton
                color="warning"
                size="l"
                icon="circle-chevron-up"
                :disabled="!canSetUp"
                :loading="busy === 'load'"
                :aria-label="langText('game.control.load')"
                @click="emit('load')"
            >
                <span class="app-game-controls__text">{{ langText('game.control.load') }}</span>
            </AppColorButton>
            <AppColorButton
                color="success"
                size="l"
                icon="circle-play"
                :disabled="!canSetUp"
                :loading="busy === 'start'"
                :aria-label="langText('game.control.start')"
                @click="emit('start')"
            >
                <span class="app-game-controls__text">{{ langText('game.control.start') }}</span>
            </AppColorButton>
            <AppColorButton
                color="danger"
                size="l"
                icon="circle-stop"
                :disabled="!canStop"
                :loading="busy === 'stop'"
                :aria-label="langText('game.control.stop')"
                @click="emit('stop')"
            >
                <span class="app-game-controls__text">{{ langText('game.control.stop') }}</span>
            </AppColorButton>
        </template>
        <AppColorButton
            v-if="preparedEnabled"
            color="primary"
            size="l"
            icon="floppy-disk"
            :aria-label="langText('game.control.prepare')"
            @click="emit('prepare')"
        >
            <span class="app-game-controls__text">{{ langText('game.control.prepare') }}</span>
        </AppColorButton>
    </div>
</template>
