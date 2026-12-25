<script setup lang="ts">
import { clock, useGameTimer } from '@/composables/useGameTimer';
import { langText } from '@/copy';
import { AppGameTimer, AppLanguageMenu, AppNavBar, AppSkipLink, AppThemeSwitch, AppToast } from '@/design-system';
import type { MenuItemProps, ShellProps } from '@/payload/types';
import { request } from '@/utils/http';
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import IdleScreen from './IdleScreen.vue';
import './StaffLayout.css';

/**
 * The frame of the staff's Vue pages: the header with the clock of the running game, theme and language (stored in the cookies
 * the Latte pages read), and the server's notices. The page's own content is the default slot.
 */
const shell = computed(() => usePage().props.shell as ShellProps);

const flat = (items: MenuItemProps[]): MenuItemProps[] => items.flatMap((item) => [item, ...flat(item.children)]);
const items = computed(() => {
    const link = (item: MenuItemProps) => ({ label: item.name, href: item.url, icon: item.icon, current: item.active });
    return shell.value.menu.map((item) =>
        item.children.length ? { label: item.name, icon: item.icon, current: item.active, children: item.children.map(link) } : link(item),
    );
});

const { left, game } = useGameTimer(shell.value.eventsUrl, shell.value.timer.offset);
// The Latte header's clock: from half an hour before the end. The idle screen has its own setting.
const headerSeconds = computed(() => clock(left.value, 30));
const idleSeconds = computed(() => clock(left.value, shell.value.timer.idleShowAfter));

const theme = ref(shell.value.theme);
const remember = (name: string, value: string) => {
    document.cookie = `${name}=${value}; path=/; max-age=31536000; samesite=lax`;
};
const setTheme = (next: 'light' | 'dark') => {
    theme.value = next;
    document.documentElement.dataset.theme = next;
    document.querySelector('meta[name="color-scheme"]')?.setAttribute('content', next);
    remember('mode', next);
};
const setLanguage = (id: string) => {
    remember('lang', id);
    window.location.reload();
};

type Notice = { id: number; message: string; title?: string; tone: 'info' | 'success' | 'warning' | 'error' };
const notices = ref<Notice[]>([]);
let next = 0;
const notify = (notice: Omit<Notice, 'id'>) => notices.value.push({ id: next++, ...notice });
const close = (id: number) => (notices.value = notices.value.filter((notice) => notice.id !== id));
watch(
    () => shell.value.notices,
    (list) =>
        list.forEach(({ type, content, title }) => notify({ message: content, title: title || undefined, tone: type === 'danger' ? 'error' : type })),
    { immediate: true },
);

// A menu link that restarts a service is posted in place, as on the Latte pages.
const restart = async (event: MouseEvent) => {
    const href = (event.target as Element).closest('a')?.getAttribute('href');
    if (!href || !flat(shell.value.menu).some((item) => item.restart && item.url === href)) return;
    event.preventDefault();
    try {
        if ((await request<string>(href, { method: 'POST' })) === 'Restarting...') {
            notify({ tone: 'info', title: langText('shell.restart.title'), message: langText('shell.restart.content') });
        }
    } catch {
        notify({ tone: 'error', title: langText('shell.error.title'), message: langText('shell.error.network') });
    }
};
</script>

<template>
    <AppSkipLink href="#main">{{ langText('shell.skip') }}</AppSkipLink>
    <div class="staff-layout__header" @click.capture="restart">
        <AppNavBar brand="LaserArenaControl" :items="items">
            <template #actions>
                <AppGameTimer v-if="headerSeconds !== null" :seconds="headerSeconds" />
                <AppThemeSwitch :theme="theme" @change="setTheme" />
                <AppLanguageMenu :languages="shell.languages" @select="setLanguage" />
            </template>
        </AppNavBar>
    </div>
    <main id="main" class="staff-layout__main" tabindex="-1">
        <slot />
    </main>
    <div class="staff-layout__toasts">
        <AppToast
            v-for="notice in notices"
            :key="notice.id"
            :tone="notice.tone"
            :title="notice.title"
            :message="notice.message"
            @close="close(notice.id)"
        />
        <slot name="toasts" />
    </div>
    <IdleScreen :game="game" :seconds="idleSeconds" />
</template>
