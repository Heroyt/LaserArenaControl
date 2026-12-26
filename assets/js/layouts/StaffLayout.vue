<script setup lang="ts">
import { clock, useGameTimer } from '@/composables/useGameTimer';
import { useNotifications } from '@/composables/useNotifications';
import { useResize } from '@/composables/useResize';
import { langText } from '@/copy';
import { AppGameTimer, AppLanguageMenu, AppNavBar, AppSkipLink, AppThemeSwitch } from '@/design-system';
import type { MenuItemProps, ShellProps } from '@/payload/types';
import { request } from '@/utils/http';
import { usePage } from '@inertiajs/vue3';
import { computed, ref, useTemplateRef, watch } from 'vue';
import IdleScreen from './IdleScreen.vue';
import NotificationStack from './NotificationStack.vue';
import './StaffLayout.css';

/**
 * The frame of the staff's Vue pages: the header with the clock of the running game, theme and language (stored in the cookies
 * the Latte pages read), and the server's notices. The page's own content is the default slot; the running version is
 * written under it, as at the foot of the Latte pages.
 */
defineProps<{
    /**
     * The page must stay in sight, so the idle screen keeps away. The new game page says so while the console is STANDBY,
     * DOWNLOAD or DOWNLOADING: LAC still takes the game for running until its results are in.
     */
    idleCovered?: boolean;
}>();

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

// The height of the pinned header (one line or two, by its content), for what pins under it or scrolls into view below it:
// `--pinned-header-size` on the root, unset (0) on a page without this frame.
const header = useTemplateRef('header');
const root = document.documentElement.style;
useResize(
    header,
    (element) => root.setProperty('--pinned-header-size', `${element.getBoundingClientRect().height}px`),
    () => root.removeProperty('--pinned-header-size'),
);

const theme = ref(shell.value.theme);
const remember = (name: string, value: string) => {
    // A cookie of a narrower path (set before these had `path=/`) would win over this one, as on the Latte pages.
    for (const segments = window.location.pathname.split('/'); segments.length > 1; segments.pop()) {
        const path = segments.join('/');
        if (path !== '') document.cookie = `${name}=; max-age=0; path=${path}`;
    }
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

// One stack with the messages of the composables (a console command's error): see NotificationStack.
const { notify, notifyError } = useNotifications();
watch(
    () => shell.value.notices,
    (list) => list.forEach(({ type, content, title }) => notify({ type, content, title, autohide: false })),
    { immediate: true },
);

// A menu link that restarts a service is posted in place, as on the Latte pages; not twice while the answer is awaited.
let restarting = false;
const restart = async (event: MouseEvent) => {
    const href = (event.target as Element).closest('a')?.getAttribute('href');
    if (!href || !flat(shell.value.menu).some((item) => item.restart && item.url === href)) return;
    event.preventDefault();
    if (restarting) return;
    restarting = true;
    try {
        if ((await request<string>(href, { method: 'POST' })) === 'Restarting...') {
            notify({ title: langText('shell.restart.title'), content: langText('shell.restart.content'), autohide: false });
        }
    } catch (error) {
        notifyError(error);
    } finally {
        restarting = false;
    }
};
</script>

<template>
    <AppSkipLink href="#main">{{ langText('shell.skip') }}</AppSkipLink>
    <div ref="header" class="staff-layout__header" @click.capture="restart">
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
    <footer class="staff-layout__footer">Laser Arena Control {{ shell.version }}</footer>
    <div class="staff-layout__toasts">
        <NotificationStack />
        <slot name="toasts" />
    </div>
    <IdleScreen :game="game" :seconds="idleSeconds" :covered="idleCovered" />
</template>
