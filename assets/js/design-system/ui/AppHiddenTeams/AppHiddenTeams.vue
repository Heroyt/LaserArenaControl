<script setup lang="ts">
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';

/** "Hidden random teams" of the mode Barvičky: the players are dealt into teams by the server, the page shows no teams. */
const model = defineModel<boolean>({ default: false });
</script>

<template>
    <AppColorButton color="primary" :outline="!model" :icon="model ? 'check' : undefined" :aria-pressed="model" @click="model = !model">
        {{ langText('setup.hiddenTeams') }}
    </AppColorButton>
</template>
