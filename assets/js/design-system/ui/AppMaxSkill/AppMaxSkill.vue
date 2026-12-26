<script setup lang="ts">
import { langText } from '../../../copy';
import './AppMaxSkill.css';

/** "Maximum skill level": a press switches between three and six stars (red and purple, as today). */
const model = defineModel<3 | 6>({ default: 3 });
</script>

<template>
    <button type="button" class="app-max-skill" :data-max="model" @click="model = model === 3 ? 6 : 3">
        <span>{{ langText('setup.maxSkill') }}:</span>
        <span class="visually-hidden">{{ model }}</span>
        <span class="app-max-skill__stars" aria-hidden="true"></span>
    </button>
</template>
