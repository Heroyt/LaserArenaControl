import { useBusy } from '@/composables/useBusy';
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { request } from '@/utils/http';
import { computed, getCurrentScope, onScopeDispose, shallowRef, toValue, watch, type MaybeRefOrGetter, type ShallowRef } from 'vue';

const STATUSES = ['DOWNLOAD', 'DOWNLOADING', 'STANDBY', 'ARMED', 'PLAYING', 'UNKNOWN'] as const;

export type ConsoleStatus = (typeof STATUSES)[number];

/** `values.status` of `GameControl`: the answer to `status`, and to a command it refuses because of it. */
type StatusResponse = { values?: { status?: string } };

/** How often the status is read: every minute, and often while the scores wait for a decision or download. */
export const POLL_MS = 60_000;
export const DOWNLOAD_POLL_MS = 5_000;

/** The console of one system, shared by everybody who watches it. */
type System = {
    readonly id: number | null;
    readonly status: ShallowRef<ConsoleStatus | null>;
    users: number;
    /** The number of the newest status read: the answer to an older one is out of date. */
    reads: number;
    reading: Promise<ConsoleStatus | null> | null;
    timer: ReturnType<typeof setInterval> | undefined;
};

// Module state: the watched systems, and the one chosen last for parts outside the game form (the idle screen).
const systems = new Map<number | null, System>();
const latest = shallowRef<System | null>(null);

/** The status of the console of the system chosen last, as last read. */
export const currentConsoleStatus = computed(() => latest.value?.status.value ?? null);

const url = (command: string, id: number | null) => (id === null ? `/control/${command}` : `/control/${command}/${id}`);

/** The console answers with what it says itself, which may be an error text. */
const known = (status: string | undefined): ConsoleStatus | null =>
    status === undefined ? null : (STATUSES.find((name) => name === status) ?? 'UNKNOWN');

/** Starts the wait for the next poll anew, as long as the status now known asks for. */
function schedule(system: System): void {
    clearInterval(system.timer);
    if (system.users === 0) return;
    const status = system.status.value;
    system.timer = setInterval(() => void share(system), status === 'DOWNLOAD' || status === 'DOWNLOADING' ? DOWNLOAD_POLL_MS : POLL_MS);
}

function apply(system: System, status: ConsoleStatus | null): void {
    if (status !== null) system.status.value = status;
    schedule(system);
}

/** A new status read; answers to the ones asked before it no longer count. */
function read(system: System): Promise<ConsoleStatus | null> {
    const number = ++system.reads;
    const reading: Promise<ConsoleStatus | null> = request<StatusResponse>(url('status', system.id))
        .then((response) => {
            const status = known(response.values?.status);
            if (number === system.reads) apply(system, status);
            return status;
        })
        .catch((error: unknown) => {
            if (system.users > 0) useNotifications().notifyError(error);
            if (number === system.reads) schedule(system);
            return null;
        })
        .finally(() => {
            if (system.reading === reading) system.reading = null;
        });
    return (system.reading = reading);
}

/** The status read in flight, or a new one: enough for polls and events, which only ask what is new. */
const share = (system: System) => system.reading ?? read(system);

function attach(id: number | null): System {
    let system = systems.get(id);
    if (!system) systems.set(id, (system = { id, status: shallowRef(null), users: 0, reads: 0, reading: null, timer: undefined }));
    if (system.users++ === 0) schedule(system);
    latest.value = system;
    return system;
}

function detach(system: System): void {
    if (--system.users > 0) return;
    clearInterval(system.timer);
    system.reads++;
    systems.delete(system.id);
}

/**
 * The console of a system: its status, kept current by the arena's events and by polling, and the commands of the new
 * game page (`GameControl`). A command shows the loading indicator and reports failures itself; it reads the status
 * again and resolves to whether the console did it, one it did without waiting for that read.
 *
 * @param systemId The system, or null for the default one.
 * @param eventsUrl The `shell.eventsUrl` prop.
 */
export function useConsoleControl(systemId: MaybeRefOrGetter<number | null>, eventsUrl: string) {
    const busy = useBusy();
    const events = useLacEvents(eventsUrl);
    const watched = shallowRef(attach(toValue(systemId)));
    void share(watched.value);

    // Synchronous, so that a command given right after the switch goes to the new system.
    watch(
        () => toValue(systemId),
        (id) => {
            const left = watched.value;
            watched.value = attach(id);
            detach(left);
            void share(watched.value);
        },
        { flush: 'sync' },
    );
    events.on(['game-imported', 'game-started', 'game-loaded'], () => void share(watched.value));
    // What happened while the connection was down may be newer than a read still in flight.
    events.onReconnect(() => void read(watched.value));
    if (getCurrentScope()) onScopeDispose(() => detach(watched.value));

    /**
     * @param then The status the console is in once it has done the command; null when only it can tell.
     */
    async function command(system: System, name: string, then: ConsoleStatus | null, body?: Record<string, unknown>): Promise<boolean> {
        let done = false;
        try {
            const response = await request<StatusResponse>(url(name, system.id), { method: 'POST', body });
            // LAC answers with the status instead of doing the command while the console is busy.
            const refused = known(response.values?.status);
            done = refused === null;
            apply(system, refused ?? then);
        } catch (error) {
            useNotifications().notifyError(error);
        }
        const reading = read(system);
        // A command the console has done frees its button at once: the status read goes on by itself.
        if (!done) await reading;
        return done;
    }

    /** Loads the game mode into the console (arms it). */
    function load(mode: string): Promise<boolean> {
        return busy.run(() => command(watched.value, 'loadSafe', 'ARMED', { mode }));
    }

    /**
     * Starts a game: an armed console starts what it has loaded, one standing by loads `mode` and starts it. Nothing
     * happens while it plays or downloads.
     *
     * @param mode The mode for a console standing by, or how to get it, asked only then (null: nothing to start).
     */
    function start(mode: string | null | (() => Promise<string | null>) = null): Promise<boolean> {
        return busy.run(async () => {
            const system = watched.value;
            const status = await read(system);
            if (status === 'ARMED') return command(system, 'startSafe', 'PLAYING', { mode: null });
            if (status !== 'STANDBY') return false;
            if (typeof mode !== 'function') return command(system, 'startSafe', 'ARMED', { mode });
            const loaded = await mode();
            return loaded === null ? false : command(system, 'startSafe', 'ARMED', { mode: loaded });
        });
    }

    /** Ends the armed or running game. */
    function stop(): Promise<boolean> {
        return busy.run(async () => {
            const system = watched.value;
            const status = await read(system);
            if (status !== 'ARMED' && status !== 'PLAYING') return false;
            return command(system, 'stop', 'STANDBY');
        });
    }

    /** While the console waits for a decision about the scores: try again. */
    const retryDownload = () => busy.run(() => command(watched.value, 'retry', null));
    /** While the console waits for a decision about the scores: give them up. */
    const cancelDownload = () => busy.run(() => command(watched.value, 'cancel', null));

    return {
        status: computed(() => watched.value.status.value),
        /** Reads the status; calls while one is running share it. */
        refresh: () => share(watched.value),
        load,
        start,
        stop,
        retryDownload,
        cancelDownload,
    };
}
