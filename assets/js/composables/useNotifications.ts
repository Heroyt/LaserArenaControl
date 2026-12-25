import { langText } from '@/copy';
import { HttpError } from '@/utils/http';
import { readonly, shallowRef } from 'vue';

export type Notification = { id: number; type: 'info' | 'success' | 'warning' | 'danger'; title: string; content: string; autohide: boolean };

export type NotificationInput = Partial<Omit<Notification, 'id' | 'content'>> & { content: string };

// Module state: one stack of messages for the application, shared by every caller and shown by the layout.
const notifications = shallowRef<readonly Notification[]>([]);
let nextId = 1;

export function useNotifications() {
    function notify(input: NotificationInput): number {
        const id = nextId++;
        notifications.value = [...notifications.value, { id, type: 'info', title: '', autohide: true, ...input }];
        return id;
    }

    function dismiss(id: number): void {
        notifications.value = notifications.value.filter((notification) => notification.id !== id);
    }

    /** A failed request: what the server said, or the error itself. */
    function notifyError(error: unknown): void {
        console.error(error);
        if (error instanceof HttpError) {
            notify({ type: 'danger', title: error.detail ? error.title : '', content: error.detail || error.title });
            return;
        }
        notify({ type: 'danger', title: langText('shell.error.title'), content: String(error) });
    }

    return { notifications: readonly(notifications), notify, notifyError, dismiss };
}
