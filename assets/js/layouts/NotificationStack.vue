<script setup lang="ts">
import { useNotifications } from '@/composables/useNotifications';
import { AppToast } from '@/design-system';
import { onBeforeUnmount, watch } from 'vue';

/** The application's messages (`useNotifications`) as toasts; those that hide by themselves go after 5 s, as on the Latte pages. */
const { notifications, dismiss } = useNotifications();

const timers = new Map<number, number>();
watch(
    notifications,
    (list) => {
        for (const { id, autohide } of list) {
            if (autohide && !timers.has(id)) {
                timers.set(
                    id,
                    window.setTimeout(() => dismiss(id), 5_000),
                );
            }
        }
    },
    { immediate: true },
);
onBeforeUnmount(() => timers.forEach((timer) => window.clearTimeout(timer)));
</script>

<template>
    <AppToast
        v-for="notification in notifications"
        :key="notification.id"
        :tone="notification.type === 'danger' ? 'error' : notification.type"
        :title="notification.title || undefined"
        :message="notification.content"
        @close="dismiss(notification.id)"
    />
</template>
