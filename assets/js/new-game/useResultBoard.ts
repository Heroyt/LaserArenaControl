/** Printing the last game, the result board's screens and the arena's gates. */
import { useBusy, type BusyKind } from '@/composables/useBusy';
import { useNotifications } from '@/composables/useNotifications';
import { request } from '@/utils/http';
import { onBeforeUnmount } from 'vue';

/** How long an event of a result board's screen lasts, in seconds (today's buttons). */
const EVENT_SECONDS = 60;

export function useResultBoard() {
    const busy = useBusy();
    let frame: HTMLIFrameElement | null = null;
    let printing = false;

    async function post(url: string, body: Record<string, unknown> | undefined, kind: BusyKind = 'small'): Promise<void> {
        await busy.run(async () => {
            try {
                await request(url, { method: 'POST', body });
                return true;
            } catch (error) {
                useNotifications().notifyError(error);
                return false;
            }
        }, kind);
    }

    /** The print view in a hidden frame, then the browser's print dialog. A press while one loads is ignored. */
    async function print(url: string): Promise<void> {
        if (printing) return;
        printing = true;
        try {
            await busy.run(async () => {
                if (!frame) {
                    frame = document.createElement('iframe');
                    frame.hidden = true;
                    document.body.append(frame);
                }
                const { promise, resolve } = Promise.withResolvers<boolean>();
                frame.onload = () => {
                    frame?.contentWindow?.print();
                    resolve(true);
                };
                frame.src = url;
                return promise;
            }, 'full');
        } finally {
            printing = false;
        }
    }

    onBeforeUnmount(() => frame?.remove());

    return {
        print,
        showLastGame: () => post('/gate/set/all', { game: 'last' }),
        gateEvent: (event: string) => post('/gate/event', { event, time: EVENT_SECONDS }),
        startGates: () => post('/api/gates/start', undefined, 'full'),
        stopGates: () => post('/api/gates/stop', undefined, 'full'),
    };
}
