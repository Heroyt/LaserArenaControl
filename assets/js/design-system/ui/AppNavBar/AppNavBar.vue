<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useId } from 'vue';
import { langText } from '../../../copy';
import './AppNavBar.css';
import type { NavItem } from './types';

/**
 * The header: brand, the main navigation and the header's controls (slot `actions`). Narrow, the list is a popover behind a menu
 * button and its groups open in place; wide, the list is a row and its groups are popovers. Plain links: navigation, not an ARIA menu.
 */
defineProps<{ brand: string; items: NavItem[] }>();

const id = useId();
const wide = ref(true);
const expanded = ref<number | null>(null);
let media: MediaQueryList | undefined;
const sync = () => {
    wide.value = media!.matches;
    expanded.value = null;
};
onMounted(() => {
    media = window.matchMedia('(width >= 62rem)');
    sync();
    media.addEventListener('change', sync);
});
onBeforeUnmount(() => media?.removeEventListener('change', sync));
</script>

<template>
    <header class="app-nav-bar" :data-wide="wide || undefined">
        <a class="app-nav-bar__brand" href="/">
            <span class="app-nav-bar__logo" aria-hidden="true"></span>
            <span class="app-nav-bar__name">{{ brand }}</span>
        </a>
        <nav class="app-nav-bar__nav" :aria-label="langText('shell.navigation.label')">
            <button
                v-if="!wide"
                type="button"
                class="app-nav-bar__toggle"
                :popovertarget="`${id}-menu`"
                :aria-label="langText('shell.navigation.toggle')"
            >
                <i class="fa-solid fa-bars" aria-hidden="true"></i>
            </button>
            <ul :id="`${id}-menu`" class="app-nav-bar__list" :popover="wide ? undefined : 'auto'">
                <li v-for="(item, index) in items" :key="item.label">
                    <template v-if="item.children">
                        <button
                            type="button"
                            class="app-nav-bar__link"
                            :id="`${id}-${index}-button`"
                            :popovertarget="wide ? `${id}-${index}` : undefined"
                            :aria-expanded="wide ? undefined : expanded === index"
                            :aria-controls="`${id}-${index}`"
                            @click="wide || (expanded = expanded === index ? null : index)"
                        >
                            <i v-if="item.icon" :class="item.icon" aria-hidden="true"></i>
                            {{ item.label }}
                            <i class="fa-solid fa-caret-down" aria-hidden="true"></i>
                        </button>
                        <ul
                            :id="`${id}-${index}`"
                            class="app-nav-bar__sub"
                            :popover="wide ? 'auto' : undefined"
                            :data-anchor="`${id}-${index}-button`"
                            :hidden="!wide && expanded !== index"
                        >
                            <li v-for="child in item.children" :key="child.href">
                                <a class="app-nav-bar__link" :href="child.href" :aria-current="child.current ? 'page' : undefined">
                                    <i v-if="child.icon" :class="child.icon" aria-hidden="true"></i>
                                    {{ child.label }}
                                </a>
                            </li>
                        </ul>
                    </template>
                    <a v-else class="app-nav-bar__link" :href="item.href" :aria-current="item.current ? 'page' : undefined">
                        <i v-if="item.icon" :class="item.icon" aria-hidden="true"></i>
                        {{ item.label }}
                    </a>
                </li>
            </ul>
        </nav>
        <div class="app-nav-bar__actions"><slot name="actions" /></div>
    </header>
</template>
