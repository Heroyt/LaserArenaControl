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
        /** The console takes commands; without it Load only writes the game file, and there is no Start and Stop. */
        controlEnabled?: boolean;
        /** Feature of prepared games. */
        preparedEnabled?: boolean;
        /** The command being sent. */
        busy?: 'load' | 'start' | 'stop';
    }>(),
    { controlEnabled: true, preparedEnabled: true, busy: undefined },
);
const emit = defineEmits<{ load: []; start: []; stop: []; prepare: [] }>();

// UNKNOWN allows all, as today's page does: the server decides, and a console that cannot be read must not lock the staff out.
const allowed = computed(() => ({
    load: !props.controlEnabled || ['STANDBY', 'ARMED', 'UNKNOWN'].includes(props.status ?? ''),
    start: ['STANDBY', 'ARMED', 'UNKNOWN'].includes(props.status ?? ''),
    stop: ['ARMED', 'PLAYING', 'UNKNOWN'].includes(props.status ?? ''),
}));
/** A button that cannot be used now stays focusable (`aria-disabled`): disabling the pressed one would drop the focus. */
const blocked = (command: 'load' | 'start' | 'stop') => !!props.busy || !allowed.value[command];
function send(command: 'load' | 'start' | 'stop') {
    if (blocked(command)) return;
    if (command === 'load') emit('load');
    else if (command === 'start') emit('start');
    else emit('stop');
}
</script>

<template>
    <div class="app-game-controls" role="group" :aria-label="langText('game.control.label')">
        <AppColorButton
            color="warning"
            size="l"
            icon="circle-chevron-up"
            :aria-disabled="blocked('load') ? 'true' : undefined"
            :loading="busy === 'load'"
            :aria-label="langText('game.control.load')"
            @click="send('load')"
        >
            <span class="app-game-controls__text">{{ langText('game.control.load') }}</span>
        </AppColorButton>
        <template v-if="controlEnabled">
            <AppColorButton
                color="success"
                size="l"
                icon="circle-play"
                :aria-disabled="blocked('start') ? 'true' : undefined"
                :loading="busy === 'start'"
                :aria-label="langText('game.control.start')"
                @click="send('start')"
            >
                <span class="app-game-controls__text">{{ langText('game.control.start') }}</span>
            </AppColorButton>
            <AppColorButton
                color="danger"
                size="l"
                icon="circle-stop"
                :aria-disabled="blocked('stop') ? 'true' : undefined"
                :loading="busy === 'stop'"
                :aria-label="langText('game.control.stop')"
                @click="send('stop')"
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
