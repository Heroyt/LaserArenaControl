<script setup lang="ts">
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppNotice from '../AppNotice/AppNotice.vue';
import './AppPackNotice.css';

/**
 * What the vests' battery packs did in the last game, above the form: lost results and switch-offs, each with its advice.
 * "Hide" hides them all until a newer game's notice (the page remembers it).
 */
defineProps<{ items: readonly { severity: 'check' | 'bad'; text: string; hint: string }[]; overviewUrl: string }>();
const emit = defineEmits<{ dismiss: [] }>();
</script>

<template>
    <div v-if="items.length" class="app-pack-notice">
        <AppNotice v-for="(item, at) in items" :key="`${at}-${item.text}`" :title="item.text" :tone="item.severity">
            {{ item.hint }}
            <template #actions>
                <a class="app-pack-notice__link" :href="overviewUrl">{{ langText('dialogs.pack.status') }}</a>
                <AppColorButton color="secondary" outline size="s" @click="emit('dismiss')">{{ langText('dialogs.pack.hide') }}</AppColorButton>
            </template>
        </AppNotice>
    </div>
</template>
