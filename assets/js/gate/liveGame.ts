import DefaultScreen from './defaultScreen';
import GateScreen from './gateScreen';
import {clockSeconds, formatClock, LiveSnapshot, HubLiveSource, LiveSource} from '../includes/liveFeed';
import {
	clockLabel,
	LiveLabels,
	readLabels,
	renderHits,
	renderPhase,
	renderRanking,
	renderTeams,
	renderWarnings,
	streakMessage,
} from '../includes/liveRender';

/** Event that asks the gate (`pages/gate.ts`) to load the screen that fits the state of the game now. */
const GATE_RELOAD_REQUEST = 'gate-reload-request';

const HITS_SHOWN = 40;
/** No answer of LAC for this long: what the screen shows is not live. */
const SILENCE_MS = 10_000;
const MESSAGE_MS = 5000;
/** The gate is not asked to reload more often than this by one screen. */
const RELOAD_REQUEST_PAUSE_MS = 10_000;

/**
 * The live screen of a running game (LAC-91). The server draws the first state; this polls the live feed and keeps the
 * clock, the ranking and the hits current. It starts when the screen is shown (not in `init`, which also runs for a
 * screen the gate then discards as the same one) and stops in `clear`.
 */
export default class LiveGame extends DefaultScreen {
	private source: LiveSource | null = null;
	private clockTimer: ReturnType<typeof setInterval> | null = null;
	private snapshot: LiveSnapshot | null = null;
	private labels: LiveLabels = {};
	private lastReloadRequest = 0;
	private startedAt = 0;
	private readonly streaks = new Map<number, number>();
	private streaksGame = '';
	private messageTimer: ReturnType<typeof setTimeout> | null = null;

	isSame(active: GateScreen): boolean {
		if (!(active instanceof LiveGame)) {
			return false;
		}
		return super.isSame(active);
	}

	animateIn() {
		super.animateIn();
		this.start();
	}

	showTimer(): boolean {
		// The screen has its own clock.
		return false;
	}

	clear() {
		this.stop();
		super.clear();
	}

	private start(): void {
		const root = this.content?.querySelector<HTMLElement>('.live-game');
		const systemId = parseInt(root?.dataset.system ?? '');
		if (!root || isNaN(systemId)) {
			return;
		}
		this.labels = readLabels(root);
		// A screen opened by hand (a TV, a tablet) goes full screen on a double click.
		root.parentElement?.addEventListener('dblclick', () => {
			void (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.());
		});
		this.startedAt = performance.now();
		this.source = new HubLiveSource(systemId, {intervalMs: 1000, withHits: true});
		this.source.start(snapshot => {
			this.snapshot = snapshot;
			this.render(root);
			this.reloadWhenOver(snapshot);
		});
		this.clockTimer = setInterval(() => {
			this.renderClock(root);
			this.renderFreshness(root);
		}, 250);
		this.renderClock(root);
	}

	private stop(): void {
		this.source?.stop();
		this.source = null;
		if (this.clockTimer !== null) {
			clearInterval(this.clockTimer);
			this.clockTimer = null;
		}
	}

	private render(root: HTMLElement): void {
		const snapshot = this.snapshot;
		const view = snapshot?.view ?? null;
		// A game that is no longer the screen's (idle, gone quiet) is not drawn over what is there: the gate reloads.
		// A hidden view is drawn all the same: it is what takes the numbers off the screen.
		if (view !== null && !view.shown && !view.hidden) {
			this.renderFreshness(root);
			return;
		}
		const phase = root.querySelector<HTMLElement>('[data-live="phase"]');
		if (phase) {
			renderPhase(phase, snapshot, this.labels);
		}
		root.classList.toggle('live-secret', view?.hidden ?? false);
		const ranking = root.querySelector<HTMLElement>('[data-live="ranking"]');
		if (ranking) {
			ranking.classList.toggle('live-crowded', (view?.players.length ?? 0) > 16);
			renderRanking(ranking, view, this.labels, true);
		}
		if (view?.hidden) {
			root.querySelector('[data-live="message"]')?.classList.remove('live-message-shown');
		}
		this.announce(root);
		const teams = root.querySelector<HTMLElement>('[data-live="teams"]');
		if (teams) {
			renderTeams(teams, view, this.labels);
		}
		const hits = root.querySelector<HTMLElement>('[data-live="hits"]');
		if (hits && snapshot) {
			renderHits(hits, snapshot.hits, view, this.labels, HITS_SHOWN);
		}
		const set = (name: string, value: string | number | null | undefined) => {
			const element = root.querySelector<HTMLElement>(`[data-live="${name}"]`);
			if (element) {
				element.textContent = value === null || value === undefined ? '–' : String(value);
			}
		};
		set('game-number', view?.gameNumber);
		set('mode', view?.mode);
		set('player-count', view?.hidden ? null : view?.players.length);
		set('hit-count', view?.hidden ? null : view?.hits);
		this.renderFreshness(root);
		this.renderClock(root);
	}

	private announce(root: HTMLElement): void {
		const view = this.snapshot?.view ?? null;
		const game = view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
		if (game !== this.streaksGame) {
			this.streaksGame = game;
			this.streaks.clear();
		}
		const text = streakMessage(this.streaks, view, this.labels);
		const box = root.querySelector<HTMLElement>('[data-live="message"]');
		if (text === null || !box) {
			return;
		}
		box.textContent = text;
		box.classList.add('live-message-shown');
		if (this.messageTimer !== null) {
			clearTimeout(this.messageTimer);
		}
		this.messageTimer = setTimeout(() => box.classList.remove('live-message-shown'), MESSAGE_MS);
	}

	/** An interrupted feed must not look live: the numbers fade and the reason is written over them. */
	private renderFreshness(root: HTMLElement): void {
		const view = this.snapshot?.view ?? null;
		const silent = performance.now() - (this.snapshot?.receivedAt ?? this.startedAt) > SILENCE_MS;
		root.classList.toggle('live-interrupted', silent || (view?.interrupted ?? false));
		const warnings = root.querySelector<HTMLElement>('[data-live="warnings"]');
		if (warnings) {
			renderWarnings(warnings, view, this.labels, silent);
		}
	}

	private renderClock(root: HTMLElement): void {
		const wrapper = root.querySelector<HTMLElement>('[data-live="clock-wrapper"]');
		const time = root.querySelector<HTMLElement>('[data-live="clock"]');
		const label = root.querySelector<HTMLElement>('[data-live="clock-label"]');
		if (!wrapper || !time || !label || !this.snapshot) {
			return;
		}
		const clock = clockSeconds(this.snapshot);
		wrapper.classList.toggle('d-none', clock === null);
		if (clock === null) {
			return;
		}
		label.textContent = clockLabel(clock.kind, this.labels);
		time.textContent = formatClock(clock.seconds);
		time.classList.toggle('live-clock-low', clock.kind === 'remaining' && clock.seconds <= 60 && clock.seconds > 0);
	}

	/**
	 * The game is over (`over`, `results`) or gone for the screens (the console is idle again, the feed went quiet): ask
	 * the gate for the screen that fits now, at most once in a while. After an import the gate reloads on its own event;
	 * this is the way out when that is missed. A game that is still being played (`entry`, `playing`) is left alone.
	 */
	private reloadWhenOver(snapshot: LiveSnapshot): void {
		const view = snapshot.view;
		if (view?.shown && view.phase !== 'over' && view.phase !== 'results') {
			return;
		}
		const now = Date.now();
		if (now - this.lastReloadRequest < RELOAD_REQUEST_PAUSE_MS) {
			return;
		}
		this.lastReloadRequest = now;
		document.dispatchEvent(new CustomEvent(GATE_RELOAD_REQUEST));
	}
}
