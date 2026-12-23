/**
 * The live feed of a running game (LAC-91), as the screens consume it.
 *
 * The data comes from `GET /api/live/{system id}` (LAC-90). A {@link LiveSource} turns it into {@link LiveSnapshot}s;
 * the screens use {@link HubLiveSource}, which reads the endpoint when the Mercure hub says there is news and polls it
 * when the hub is silent.
 */
import {hubTopicUrl, subscribeHub} from './hub';

export type LivePhase = 'idle' | 'setup' | 'entry' | 'playing' | 'over' | 'results';

export interface LivePlayer {
	vest: number,
	name: string,
	team: number,
	position: number | null,
	/** LaserLiga code of the player, when the loaded game knows the account */
	code: string | null,
	hits: number,
	/** How many times the player was hit */
	deaths: number,
	/** Hits on teammates, part of `hits` */
	ownHits: number,
	/** Approximate (not every hit arrives); null when the rules of the game are not known */
	score: number | null,
	/** Hits on opponents in a row without being hit */
	streak: number,
	bestStreak: number,
	/** Seconds until the pack of a hit player is back in play; null when in play or unknown */
	deadFor?: number | null,
	/** The console's time of the hit that put the pack out */
	hitAt?: string | null,
	/** The one power on the pack now; `left` are the seconds it still lasts, null for a shield (until a hit) */
	/** `t` is the game time of the pickup, `pod` the minipod it came from when the agent saw it */
	power?: { type: string, since: string, left: number | null, t?: number | null, pod?: number | null } | null,
	/** The 2nd case of the name, from the server */
	genitive?: string,
	/** `m`, `f` or `o`, guessed from the name by the server */
	gender?: string,
}

export interface LiveTeam {
	team: number,
	name: string,
	players: number,
	hits: number,
	score: number | null,
}

/** What the server worked out of the stored game state at the moment of the request (`LiveGameView`). */
export interface LiveView {
	systemId: number,
	systemType: string,
	run: string,
	gameSeq: number,
	game: string | null,
	phase: LivePhase | null,
	ended: boolean,
	stale: boolean,
	shown: boolean,
	remainingSeconds: number | null,
	startsInSeconds: number | null,
	lengthSeconds: number | null,
	hits: number,
	mode: string | null,
	partial: boolean,
	players: LivePlayer[],
	teams: LiveTeam[],
	/** Names of the minipods by their unit, where the result file has one */
	mines?: Record<string, string>,
	/** Lives minipods took from a team or a pack, the last of them */
	lives?: { seq: number, t: number, team: number | null, vest: number | null, taken: number | null }[],
	lostEvents: number,
	updatedAt: string | null,
	/** Why there are no scores; null when there are */
	unscored: string | null,
	/** `HH:MM` since when hits may be missing from the counts */
	incompleteSince: string | null,
	/** The agent has not been heard from for a while */
	interrupted: boolean,
	gameNumber: number | null,
	/** The hidden end of the game: only the clock and the team names, or the frozen picture from before it */
	hidden: boolean,
	/** In the hidden end: players, teams and hits are those of the last moment before it */
	frozen?: boolean,
}

export interface LiveHit {
	seq: number,
	/** Seconds since the start of the game */
	t: number,
	/** Vest numbers */
	shooter: number,
	target: number,
	targetTeam: number | null,
}

export interface LiveSnapshot {
	systemId: number,
	run: string | null,
	lastSeq: number | null,
	lostEvents: number,
	dropped: number,
	merged: number,
	updatedAt: string | null,
	view: LiveView | null,
	/** The latest hits of the current game, oldest first */
	hits: LiveHit[],
	/** `performance.now()` when the answer arrived: the base of the countdown */
	receivedAt: number,
}

export type LiveListener = (snapshot: LiveSnapshot) => void;

export interface LiveSource {
	/** Start delivering snapshots. Calling it again replaces the listener. */
	start(listener: LiveListener, onError?: (error: unknown) => void): void;

	/** Stop for good: nothing is delivered after it returns. */
	stop(): void;
}

interface LiveGameResponse {
	system: { id: number, name: string },
	run: string | null,
	lastSeq: number | null,
	lostEvents: number | null,
	dropped: number | null,
	merged: number | null,
	updatedAt: string | null,
	view: LiveView | null,
	events?: { seq: number, event: string, data: Record<string, unknown> }[],
}

export interface PollingOptions {
	/** Pause between the end of one request and the next one */
	intervalMs?: number,
	/** Keep the hits of the game (needs the event list, which is more data) */
	withHits?: boolean,
	/** How many hits to keep */
	maxHits?: number,
	/** The staff's view, with the hidden end of a game */
	full?: boolean,
	/** Do not poll while the page is hidden */
	pauseWhenHidden?: boolean,
}

const MAX_BACKOFF_MS = 10_000;
/** Updates of the hub in quick succession (hits) ask for the state at most this often */
const MIN_PUSH_GAP_MS = 250;
/** While the hub sends updates of the system, polling is only a safety net */
const PUSH_POLL_INTERVAL_MS = 5000;
const PUSH_TRUSTED_MS = 10_000;

/**
 * Polls `GET /api/live/{id}`: the whole state each time and, when hits are wanted, only the events after the last one it
 * has seen.
 */
export class PollingLiveSource implements LiveSource {
	private readonly intervalMs: number;
	private readonly withHits: boolean;
	private readonly full: boolean;
	private readonly maxHits: number;
	private readonly pauseWhenHidden: boolean;

	private listener: LiveListener | null = null;
	private onError: ((error: unknown) => void) | undefined;
	private timer: number | undefined;
	private abort: AbortController | null = null;
	private failures = 0;
	private running = false;
	private waitingForVisible = false;
	private requesting = false;
	private requestedAt = 0;
	private refreshWanted = false;
	private pushedAt = -Infinity;

	private run: string | null = null;
	private gameSeq: number | null = null;
	private after = 0;
	private hits: LiveHit[] = [];

	constructor(private readonly systemId: number, options: PollingOptions = {}) {
		this.intervalMs = options.intervalMs ?? 1000;
		this.withHits = options.withHits ?? false;
		this.full = options.full ?? false;
		this.maxHits = options.maxHits ?? 50;
		this.pauseWhenHidden = options.pauseWhenHidden ?? false;
	}

	/** The hub has news of the system: fetch now, and poll lazily while it keeps saying so. */
	pushed(): void {
		this.pushedAt = performance.now();
		this.refresh();
	}

	/** Fetch the state now, or right after the request that is running. */
	refresh(): void {
		if (!this.running || this.waitingForVisible) {
			return;
		}
		if (this.requesting) {
			this.refreshWanted = true;
			return;
		}
		window.clearTimeout(this.timer);
		this.schedule(Math.max(0, this.requestedAt + MIN_PUSH_GAP_MS - performance.now()));
	}

	start(listener: LiveListener, onError?: (error: unknown) => void): void {
		this.listener = listener;
		this.onError = onError;
		if (this.running) {
			return;
		}
		this.running = true;
		document.addEventListener('visibilitychange', this.onVisibility);
		this.tick();
	}

	stop(): void {
		this.running = false;
		this.listener = null;
		this.onError = undefined;
		document.removeEventListener('visibilitychange', this.onVisibility);
		window.clearTimeout(this.timer);
		this.abort?.abort();
		this.abort = null;
		this.requesting = false;
		this.refreshWanted = false;
		this.waitingForVisible = false;
	}

	private readonly onVisibility = (): void => {
		if (this.running && this.waitingForVisible && !document.hidden) {
			this.waitingForVisible = false;
			this.tick();
		}
	};

	private schedule(delayMs: number): void {
		if (!this.running) {
			return;
		}
		this.timer = window.setTimeout(() => {
			if (this.pauseWhenHidden && document.hidden) {
				// The visibilitychange event wakes it up.
				this.waitingForVisible = true;
				return;
			}
			this.tick();
		}, delayMs);
	}

	/** The pause after an answered request */
	private nextDelay(restarted: boolean): number {
		if (this.refreshWanted) {
			this.refreshWanted = false;
			return MIN_PUSH_GAP_MS;
		}
		// A new run of the agent numbers its events from 1 again: fetch the game's events from the start at once.
		if (restarted) {
			return 0;
		}
		if (performance.now() - this.pushedAt < PUSH_TRUSTED_MS) {
			return Math.max(this.intervalMs, PUSH_POLL_INTERVAL_MS);
		}
		return this.intervalMs;
	}

	private async tick(): Promise<void> {
		const abort = new AbortController();
		this.abort = abort;
		this.requesting = true;
		this.requestedAt = performance.now();
		try {
			const params = new URLSearchParams();
			if (this.withHits) {
				params.set('events', '1');
				params.set('after', String(this.after));
				params.set('limit', '500');
			}
			if (this.full) {
				params.set('full', '1');
			}
			const query = params.toString();
			const response = await fetch(`/api/live/${this.systemId}${query === '' ? '' : '?' + query}`, {
				headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
				cache: 'no-store',
				signal: abort.signal,
			});
			if (!response.ok) {
				throw new Error(`Live feed answered ${response.status}`);
			}
			const body = await response.json() as LiveGameResponse;
			if (!this.running || abort.signal.aborted) {
				return;
			}
			this.requesting = false;
			this.failures = 0;
			const restarted = this.absorb(body);
			this.listener?.(this.snapshot(body));
			this.schedule(this.nextDelay(restarted));
		} catch (error) {
			if (!this.running || abort.signal.aborted) {
				return;
			}
			this.requesting = false;
			this.refreshWanted = false;
			this.failures++;
			this.onError?.(error);
			this.schedule(Math.min(MAX_BACKOFF_MS, this.intervalMs * 2 ** this.failures));
		}
	}

	/**
	 * Fold the events of an answer into the hits. Returns true when the feed changed so much (another run of the
	 * agent) that the events have to be asked for again from the start.
	 */
	private absorb(body: LiveGameResponse): boolean {
		const run = body.run ?? null;
		const gameSeq = body.view?.gameSeq ?? null;
		let restarted = false;
		if (run !== this.run) {
			restarted = this.run !== null && this.withHits;
			this.run = run;
			this.after = 0;
			this.hits = [];
			if (restarted) {
				// These events were asked for after the old run's last number: they would move `after` past the new
				// run's earlier ones. The next request asks from its start.
				this.gameSeq = gameSeq;
				return true;
			}
		}
		if (gameSeq !== this.gameSeq) {
			this.gameSeq = gameSeq;
			this.hits = [];
		}
		// The hidden end shows the picture frozen before it, or nothing of the game.
		if (body.view?.hidden) {
			const last = body.view.frozen ? body.lastSeq ?? 0 : 0;
			this.hits = this.hits.filter(hit => hit.seq <= last);
		}
		for (const event of body.events ?? []) {
			this.after = Math.max(this.after, event.seq);
			if (event.event !== 'hit') {
				continue;
			}
			const data = event.data;
			if (typeof data.t !== 'number' || typeof data.shooter !== 'number' || typeof data.target !== 'number') {
				continue;
			}
			this.hits.push({
				seq: event.seq,
				t: data.t,
				shooter: data.shooter,
				target: data.target,
				targetTeam: typeof data.targetTeam === 'number' ? data.targetTeam : null,
			});
		}
		if (this.hits.length > this.maxHits) {
			this.hits = this.hits.slice(-this.maxHits);
		}
		return restarted;
	}

	private snapshot(body: LiveGameResponse): LiveSnapshot {
		return {
			systemId: body.system.id,
			run: body.run ?? null,
			lastSeq: body.lastSeq ?? null,
			lostEvents: body.lostEvents ?? 0,
			dropped: body.dropped ?? 0,
			merged: body.merged ?? 0,
			updatedAt: body.updatedAt ?? null,
			view: body.view ?? null,
			hits: [...this.hits],
			receivedAt: performance.now(),
		};
	}
}

/**
 * The seconds to show on the clock of a snapshot now: the remaining time of a running game, or the time to its start
 * while the players enter. Null when there is nothing to count (also once the game is over).
 */
export function clockSeconds(snapshot: LiveSnapshot, now: number = performance.now()): { kind: 'remaining' | 'startsIn', seconds: number } | null {
	const view = snapshot.view;
	if (!view) {
		return null;
	}
	const elapsed = Math.max(0, (now - snapshot.receivedAt) / 1000);
	if (view.remainingSeconds !== null && view.phase === 'playing') {
		return {kind: 'remaining', seconds: Math.max(0, view.remainingSeconds - elapsed)};
	}
	if (view.startsInSeconds !== null && view.phase === 'entry') {
		return {kind: 'startsIn', seconds: Math.max(0, view.startsInSeconds - elapsed)};
	}
	return null;
}

export function formatClock(seconds: number): string {
	const whole = Math.max(0, Math.ceil(seconds));
	const minutes = Math.floor(whole / 60).toString().padStart(2, '0');
	return `${minutes}:${(whole % 60).toString().padStart(2, '0')}`;
}

/**
 * The polled feed, driven by the hub (LAC-23): an update on the system's topic asks for the state at once, and while
 * updates arrive the polling slows down. Without the hub it polls as {@link PollingLiveSource} does.
 */
export class HubLiveSource implements LiveSource {
	private readonly poll: PollingLiveSource;
	private unsubscribe: (() => void) | null = null;

	constructor(private readonly systemId: number, options: PollingOptions = {}) {
		this.poll = new PollingLiveSource(systemId, options);
	}

	start(listener: LiveListener, onError?: (error: unknown) => void): void {
		this.poll.start(listener, onError);
		const url = hubTopicUrl(`lac/live/${this.systemId}`);
		if (this.unsubscribe === null && url !== null) {
			this.unsubscribe = subscribeHub(url, {
				message: () => this.poll.pushed(),
				reconnected: () => this.poll.refresh(),
			});
		}
	}

	stop(): void {
		this.unsubscribe?.();
		this.unsubscribe = null;
		this.poll.stop();
	}
}
