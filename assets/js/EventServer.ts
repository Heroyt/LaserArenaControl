import {triggerEvent} from './api/endpoints/events';
import {subscribeHub} from './includes/hub';

export interface EvWindow extends Window {
	EventServerInstance: EventServer
}

declare let window: EvWindow;

/** The events LAC triggers itself; `data-toggle="event"` buttons add their own. */
export type LacEventType = 'game-imported' | 'game-started' | 'game-loaded' | 'gate-reload' | (string & {});

/** The envelope of an update of the arena-wide topic (`App\Services\EventService`) */
export interface LacEvent<T = unknown> {
	type: LacEventType,
	data: T,
	/** Unix time of the event */
	time: number,
}

export type LacEventListener = (event: LacEvent) => void;

/**
 * Singleton class for the events of the arena
 */
class EventServer {

	private readonly listeners: { [type: string]: LacEventListener[] } = {};
	private readonly reconnectListeners: (() => void)[] = [];

	constructor() {
		this.connect();
		this.initTriggers();
	}

	/**
	 * Add a callback to event(s)
	 */
	addEventListener(event: LacEventType | LacEventType[], callback: LacEventListener) {
		for (const type of Array.isArray(event) ? event : [event]) {
			(this.listeners[type] ??= []).push(callback);
		}
	}

	/**
	 * Called when the connection to the hub is back: events triggered meanwhile are lost, a page that shows the state
	 * of the arena should load it again.
	 */
	addReconnectListener(callback: () => void) {
		this.reconnectListeners.push(callback);
	}

	/**
	 * Initializes all buttons that trigger events
	 */
	private initTriggers() {
		(document.querySelectorAll(`[data-toggle="event"]`) as NodeListOf<HTMLButtonElement>).forEach(btn => {
			const event = btn.dataset.event;
			if (!event) {
				return;
			}
			const trigger = async () => {
				await triggerEvent(event);
			};
			btn.addEventListener('click', trigger);
			btn.addEventListener('trigger-event', trigger);
		});
	}

	private connect() {
		if (typeof eventSourceURI !== 'string' || eventSourceURI === '') {
			return;
		}
		subscribeHub(eventSourceURI, {
			message: data => this.dispatch(data as LacEvent),
			reconnected: () => this.reconnectListeners.forEach(callback => callback()),
		});
	}

	private dispatch(event: LacEvent) {
		this.listeners[event?.type]?.forEach(callback => callback(event));
	}
}

const EventServerInstance = new EventServer();
window.EventServerInstance = EventServerInstance;
export default EventServerInstance;
