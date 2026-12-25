<script setup lang="ts">
import { useId } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import './AppGatesButtons.css';

/** Gates on and off (feature gates with addresses set). */
defineEmits<{ start: []; stop: [] }>();
const id = useId();
</script>

<template>
    <section class="app-gates-buttons" :aria-labelledby="id">
        <h2 :id="id" class="app-gates-buttons__title">{{ langText('setup.gates.title') }}</h2>
        <div class="app-gates-buttons__group">
            <AppColorButton color="success" @click="$emit('start')">{{ langText('setup.gates.on') }}</AppColorButton>
            <AppColorButton color="danger" @click="$emit('stop')">{{ langText('setup.gates.off') }}</AppColorButton>
        </div>
    </section>
</template>
