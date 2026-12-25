<script setup lang="ts">
import { computed, useId } from 'vue';
import { langText } from '../../../copy';
import './AppLanguageMenu.css';

/** The language: the current flag opens a popover with every language. */
const props = defineProps<{ languages: { id: string; country: string; flag: string; current: boolean }[] }>();
defineEmits<{ select: [id: string] }>();

const id = useId();
const current = computed(() => props.languages.find((language) => language.current) ?? props.languages[0]);
</script>

<template>
    <div class="app-language-menu">
        <button
            type="button"
            class="app-language-menu__trigger"
            :popovertarget="id"
            :aria-label="`${langText('shell.language')}: ${current?.country}`"
        >
            <img :src="current?.flag" alt="" width="32" height="32" />
            <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
        </button>
        <ul :id="id" class="app-language-menu__list" popover="auto">
            <li v-for="language in languages" :key="language.id">
                <button
                    type="button"
                    class="app-language-menu__item"
                    :aria-current="language.current || undefined"
                    @click="$emit('select', language.id)"
                >
                    <img :src="language.flag" alt="" width="32" height="32" />
                    {{ language.country }}
                </button>
            </li>
        </ul>
    </div>
</template>
