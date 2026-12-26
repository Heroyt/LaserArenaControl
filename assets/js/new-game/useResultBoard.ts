/** Printing the last game, the result board's screens and the arena's gates. */
import { useBusy, type BusyKind } from '@/composables/useBusy';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import { request } from '@/utils/http';
import { onBeforeUnmount } from 'vue';

/** How long an event of a result board's screen lasts, in seconds (today's buttons). */
const EVENT_SECONDS = 60;
/** A print view that has not loaded by now is given up: the server renders it in a moment. */
const PRINT_TIMEOUT_MS = 20_000;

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
                const fail = () => {
                    useNotifications().notify({ type: 'danger', content: langText('shell.error.network') });
                    resolve(false);
                };
                // A browser that cannot load the view may fire no load at all, and the indicator would stay for ever.
                const late = window.setTimeout(() => {
                    if (frame) frame.onload = null;
                    fail();
                }, PRINT_TIMEOUT_MS);
                frame.onload = () => {
                    clearTimeout(late);
                    try {
                        frame?.contentWindow?.print();
                        resolve(true);
                    } catch (error) {
                        // The frame holds the browser's own error page (the server is away), which cannot be printed.
                        console.error(error);
                        fail();
                    }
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
