<script setup lang="ts">
import { useId } from 'vue';
import { langText } from '../../../copy';
import './AppHideResults.css';

/** The switch "hide results on the scoreboard" (today's Bootstrap switch): a native checkbox that is a switch. */
const model = defineModel<boolean>({ default: false });
const id = useId();
</script>

<template>
    <div class="app-hide-results">
        <input :id="id" v-model="model" type="checkbox" role="switch" class="app-hide-results__switch" />
        <label :for="id" class="app-hide-results__label">{{ langText('setup.hideResults') }}</label>
    </div>
</template>
