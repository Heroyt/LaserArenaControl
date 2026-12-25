/**
 * Subscriptions to the Mercure hub (LAC-23). Kept to what the oldest kiosk iPad runs (D11): `EventSource` and `URL`.
 */

declare global {
	/** The subscribe URL of the arena-wide events, set by the layout */
	const eventSourceURI: string;
}

export interface HubHandlers {
	/** The decoded JSON of an update */
	message(data: unknown): void,

	/** Connected again after the connection was lost (or not made at first): updates sent meanwhile are not replayed */
	reconnected?(): void,
}

const MIN_RETRY_MS = 1000;
const MAX_RETRY_MS = 30_000;

/**
 * The subscribe URL of another topic of the same hub. Null on a page without the hub.
 */
export function hubTopicUrl(topic: string): string | null {
	if (typeof eventSourceURI !== 'string' || eventSourceURI === '') {
		return null;
	}
	const url = new URL(eventSourceURI, window.location.href);
	url.searchParams.set('match', topic);
	return url.toString();
}

/**
 * Listen to a subscribe URL until the returned function is called.
 *
 * `EventSource` reconnects by itself after a dropped connection. When it gives up (the hub or the proxy in front of it
 * answered with an error) a new one is made, with a growing delay, so a hub that is down is not hammered and a hub that
 * comes back is found without reloading the page.
 */
export function subscribeHub(url: string, handlers: HubHandlers): () => void {
	let source: EventSource | null = null;
	let timer: number | undefined;
	let retryMs = MIN_RETRY_MS;
	let lost = false;

	const connect = () => {
		const current = new EventSource(url);
		source = current;
		current.onopen = () => {
			retryMs = MIN_RETRY_MS;
			if (lost) {
				lost = false;
				handlers.reconnected?.();
			}
		};
		current.onmessage = (event: MessageEvent<string>) => {
			let data: unknown;
			try {
				data = JSON.parse(event.data);
			} catch (error) {
				console.error('Invalid update of the event hub', error);
				return;
			}
			handlers.message(data);
		};
		current.onerror = () => {
			lost = true;
			if (current.readyState === EventSource.CLOSED) {
				current.close();
				timer = window.setTimeout(connect, retryMs);
				retryMs = Math.min(MAX_RETRY_MS, retryMs * 2);
			}
		};
	};
	connect();

	// A page kept for "back" (bfcache) keeps its connections; a browser allows six to one host, so a few kept pages would
	// leave none for the next. It gives its own up when put away and connects again when it returns.
	const hide = () => {
		window.clearTimeout(timer);
		source?.close();
		source = null;
	};
	const show = (event: PageTransitionEvent) => {
		if (event.persisted && source === null) {
			connect();
			handlers.reconnected?.();
		}
	};
	window.addEventListener('pagehide', hide);
	window.addEventListener('pageshow', show);

	return () => {
		window.removeEventListener('pagehide', hide);
		window.removeEventListener('pageshow', show);
		hide();
	};
}
