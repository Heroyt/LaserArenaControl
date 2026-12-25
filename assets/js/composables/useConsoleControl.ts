import { useBusy } from '@/composables/useBusy';
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { HttpError, request } from '@/utils/http';
import { getCurrentScope, onScopeDispose, readonly, shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue';

export type ConsoleStatus = 'DOWNLOAD' | 'DOWNLOADING' | 'STANDBY' | 'ARMED' | 'PLAYING';

type StatusResponse = { values?: { status?: ConsoleStatus } };

/** How often the status is read: every minute, and often while the console downloads by itself. */
export const POLL_MS = 60_000;
export const DOWNLOADING_POLL_MS = 5_000;

// Module state: the console's status as last read, also for parts outside the game form (the idle screen).
const consoleStatus = shallowRef<ConsoleStatus | null>(null);

/** The status of the console as last read by any `useConsoleControl`. */
export const currentConsoleStatus = readonly(consoleStatus);

/**
 * The console of a system: its status, kept current by the arena's events and by polling, and the commands of the new
 * game page (`GameControl`). A command shows the loading indicator and reports failures itself; it resolves to whether
 * the console did it.
 *
 * @param systemId The system, or null for the default one.
 * @param eventsUrl The `shell.eventsUrl` prop.
 */
export function useConsoleControl(systemId: MaybeRefOrGetter<number | null>, eventsUrl: string) {
    const busy = useBusy();
    const notifications = useNotifications();
    const events = useLacEvents(eventsUrl);
    let reading: Promise<ConsoleStatus | null> | null = null;
    let timer: ReturnType<typeof setInterval> | undefined;

    const url = (command: string) => {
        const id = toValue(systemId);
        return id === null ? `/control/${command}` : `/control/${command}/${id}`;
    };

    function setStatus(status: ConsoleStatus): void {
        if (consoleStatus.value === 'DOWNLOADING' && status !== 'DOWNLOADING') poll(POLL_MS);
        else if (consoleStatus.value !== 'DOWNLOADING' && status === 'DOWNLOADING') poll(DOWNLOADING_POLL_MS);
        consoleStatus.value = status;
    }

    function poll(every: number): void {
        clearInterval(timer);
        timer = setInterval(() => void refresh(), every);
    }

    /** Reads the status; calls while one is running share it. */
    function refresh(): Promise<ConsoleStatus | null> {
        reading ??= request<StatusResponse>(url('status'))
            .then((response) => {
                const status = response.values?.status ?? null;
                if (status !== null) setStatus(status);
                return status;
            })
            .catch((error: unknown) => {
                notifications.notifyError(error);
                return null;
            })
            .finally(() => (reading = null));
        return reading;
    }

    function failed(error: unknown): false {
        notifications.notifyError(error);
        // LAC answers a command during a download with the status instead of doing it.
        if (error instanceof HttpError && (error.body as { message?: unknown } | null)?.message === 'DOWNLOAD') setStatus('DOWNLOAD');
        return false;
    }

    /** A command LAC answers with a status instead of doing it, when the console is busy. */
    async function command(name: string, body: Record<string, unknown>, then: ConsoleStatus): Promise<boolean> {
        const response = await request<StatusResponse>(url(name), { method: 'POST', body });
        if (response.values?.status !== undefined) {
            setStatus(response.values.status);
            return false;
        }
        setStatus(then);
        return true;
    }

    /** Loads the game mode into the console (arms it). */
    function load(mode: string): Promise<boolean> {
        return busy.run(() => command('loadSafe', { mode }, 'ARMED').catch(failed));
    }

    /**
     * Starts a game: an armed console starts what it has loaded, one standing by loads `mode` and starts it. Nothing
     * happens while it plays or downloads.
     */
    function start(mode: string | null = null): Promise<boolean> {
        return busy.run(async () => {
            const status = await refresh();
            if (status === 'ARMED') return command('startSafe', { mode: null }, 'PLAYING').catch(failed);
            if (status === 'STANDBY') return command('startSafe', { mode }, 'ARMED').catch(failed);
            return false;
        });
    }

    /** Ends the armed or running game. */
    function stop(): Promise<boolean> {
        return busy.run(async () => {
            const status = await refresh();
            if (status !== 'ARMED' && status !== 'PLAYING') return false;
            return command('stop', {}, 'STANDBY').catch(failed);
        });
    }

    /** A command whose outcome only the next status tells. */
    function decide(name: string): Promise<boolean> {
        return busy.run(async () => {
            try {
                await request(url(name), { method: 'POST' });
            } catch (error) {
                return failed(error);
            }
            await refresh();
            return true;
        });
    }

    /** While the console waits for a decision about the scores: try again. */
    const retryDownload = () => decide('retry');
    /** While the console waits for a decision about the scores: give them up. */
    const cancelDownload = () => decide('cancel');

    events.on(['game-imported', 'game-started', 'game-loaded'], () => void refresh());
    events.onReconnect(() => void refresh());
    watch(
        () => toValue(systemId),
        () => void refresh(),
        { immediate: true },
    );
    poll(POLL_MS);
    if (getCurrentScope()) onScopeDispose(() => clearInterval(timer));

    return { status: currentConsoleStatus, refresh, load, start, stop, retryDownload, cancelDownload };
}
