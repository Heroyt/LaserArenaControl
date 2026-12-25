import { subscribeHub } from '@/includes/hub';
import { getCurrentScope, onScopeDispose } from 'vue';

/** The events LAC publishes on the arena's topic (App\Services\EventService). */
export type LacEventType = 'game-imported' | 'game-started' | 'game-loaded' | 'gate-reload' | (string & {});

export type LacEvent = { type: LacEventType; data: unknown; time: number };

type Listener = (event: LacEvent) => void;

// Module state: one connection to the hub for the application, opened by the first listener and kept for the page's life.
let close: (() => void) | null = null;
const listeners = new Map<LacEventType, Set<Listener>>();
const reconnectListeners = new Set<() => void>();

/**
 * Listen to the arena's events. A listener added inside a component or effect scope is removed with it.
 *
 * @param url The subscribe address (the `shell.eventsUrl` prop); empty without a hub.
 */
export function useLacEvents(url: string) {
    function connect(): void {
        if (close !== null || url === '') return;
        close = subscribeHub(url, {
            message: (data) => {
                const event = data as LacEvent;
                listeners.get(event?.type)?.forEach((listener) => listener(event));
            },
            reconnected: () => reconnectListeners.forEach((listener) => listener()),
        });
    }

    function add<T>(set: Set<T>, listener: T): () => void {
        connect();
        set.add(listener);
        const off = () => void set.delete(listener);
        if (getCurrentScope()) onScopeDispose(off);
        return off;
    }

    /** Returns the function that stops listening. */
    function on(types: LacEventType | LacEventType[], listener: Listener): () => void {
        const offs = (Array.isArray(types) ? types : [types]).map((type) => {
            let set = listeners.get(type);
            if (!set) listeners.set(type, (set = new Set()));
            return add(set, listener);
        });
        return () => offs.forEach((off) => off());
    }

    /** Called when the connection is back: events sent meanwhile are lost, so reload the state they would change. */
    function onReconnect(listener: () => void): () => void {
        return add(reconnectListeners, listener);
    }

    return { on, onReconnect };
}

/** Closes the connection and forgets the listeners (tests). */
export function resetLacEvents(): void {
    close?.();
    close = null;
    listeners.clear();
    reconnectListeners.clear();
}
