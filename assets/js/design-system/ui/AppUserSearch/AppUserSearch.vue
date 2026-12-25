<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import { announce } from '../announce';
import '../AppField/AppField.css';
import AppModal from '../AppModal/AppModal.vue';
import AppTextField from '../AppTextField/AppTextField.vue';
import type { PlayerSuggestion } from '../gameTypes';
import './AppUserSearch.css';

/**
 * Looks a registered player up by name, e-mail or code. The page searches (local and public together, after a pause in
 * the typing) and hands the answers in; the query starts as the row's name. ↓ goes from the field into the list, ↑ ↓
 * move in it, Enter or a press picks; Enter in the field does nothing. A tap beside the dialog does not close it.
 */
export interface SearchResult extends PlayerSuggestion {
    email?: string | null;
}

const props = defineProps<{ results: readonly SearchResult[]; loading: boolean }>();
const emit = defineEmits<{ pick: [result: SearchResult]; close: [] }>();
const open = defineModel<boolean>('open', { default: false });
const query = defineModel<string>('query', { default: '' });

const none = computed(() => !props.loading && query.value.trim() !== '' && props.results.length === 0);
// What the search found, said once it is complete.
watch(
    () => props.loading,
    (loading) => {
        if (loading || !open.value || !query.value.trim()) return;
        const count = props.results.length;
        announce(
            count ? langTextPlural('dialogs.search.found.one', 'dialogs.search.found.plural', count, { count }) : langText('dialogs.search.none'),
        );
    },
);

const root = ref<HTMLElement>();
const buttons = () => [...(root.value?.querySelectorAll<HTMLButtonElement>('.app-user-search__result') ?? [])];
function down() {
    buttons()[0]?.focus();
}
function move(event: KeyboardEvent) {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
    event.preventDefault();
    const list = buttons();
    const next = list.indexOf(event.currentTarget as HTMLButtonElement) + (event.key === 'ArrowDown' ? 1 : -1);
    if (next < 0) root.value?.querySelector('input')?.focus();
    else list[Math.min(next, list.length - 1)]?.focus();
}
function pick(result: SearchResult) {
    emit('pick', result);
    open.value = false;
}
</script>

<template>
    <AppModal v-model:open="open" class="app-user-search" keep-on-backdrop :title="langText('dialogs.search.title')" @close="emit('close')">
        <div ref="root" class="app-user-search__body">
            <AppTextField
                v-model="query"
                class="app-field"
                type="search"
                autofocus
                autocomplete="off"
                enterkeyhint="search"
                :label="langText('dialogs.search.label')"
                :placeholder="langText('dialogs.search.placeholder')"
                @keydown.down.prevent="down"
                @keydown.enter.prevent
            />
            <ul v-if="results.length" class="app-user-search__results" :aria-label="langText('dialogs.search.results')">
                <li v-for="result in results" :key="result.code">
                    <button type="button" class="app-user-search__result" @click="pick(result)" @keydown="move">
                        {{ result.code }}: {{ result.nickname }}
                        <span v-if="result.email" class="app-user-search__email">({{ result.email }})</span>
                    </button>
                </li>
            </ul>
            <p v-if="loading" class="app-user-search__state">
                <i class="fa-solid fa-spinner app-user-search__spinner" aria-hidden="true"></i>
                {{ langText('dialogs.search.searching') }}
            </p>
            <p v-else-if="none" class="app-user-search__state">{{ langText('dialogs.search.none') }}</p>
        </div>
    </AppModal>
</template>
