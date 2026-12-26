<script setup lang="ts">
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import type { PackSign } from '../gameTypes';
import './AppPackReasons.css';

/**
 * Why a vest's battery pack has a sign (the content of the popover of the sign): the reasons with what to do, "Charged" for a battery
 * reason and the way to the overview of all packs.
 */
defineProps<{ sign: PackSign; overviewUrl: string }>();
defineEmits<{ charged: [] }>();
</script>

<template>
    <div class="app-pack-reasons">
        <p class="app-pack-reasons__title">{{ sign.label }}</p>
        <ul class="app-pack-reasons__list">
            <li v-for="reason in sign.reasons" :key="reason.text">
                <p class="app-pack-reasons__text">{{ reason.text }}</p>
                <p class="app-pack-reasons__hint">{{ reason.hint }}</p>
            </li>
        </ul>
        <div class="app-pack-reasons__actions">
            <AppColorButton v-if="sign.battery" color="success" outline size="s" @click="$emit('charged')">
                {{ langText('setup.pack.charged') }}
            </AppColorButton>
            <a :href="overviewUrl">{{ langText('setup.pack.overview') }}</a>
        </div>
    </div>
</template>
