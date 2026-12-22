import DefaultScreen from './defaultScreen';
import GateScreen from './gateScreen';
import {clockSeconds, formatClock, LiveSnapshot, PollingLiveSource, LiveSource} from '../includes/liveFeed';
import {clockLabel, LiveLabels, readLabels, renderHits, renderPhase, renderRanking} from '../includes/liveRender';

/** Event that asks the gate (`pages/gate.ts`) to load the screen that fits the state of the game now. */
const GATE_RELOAD_REQUEST = 'gate-reload-request';

const HITS_SHOWN = 9;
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
		this.source = new PollingLiveSource(systemId, {intervalMs: 1000, withHits: true});
		this.source.start(snapshot => {
			this.snapshot = snapshot;
			this.render(root);
			this.reloadWhenOver(snapshot);
		});
		this.clockTimer = setInterval(() => this.renderClock(root), 250);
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
		const phase = root.querySelector<HTMLElement>('[data-live="phase"]');
		if (phase) {
			renderPhase(phase, snapshot, this.labels);
		}
		const ranking = root.querySelector<HTMLElement>('[data-live="ranking"]');
		if (ranking) {
			renderRanking(ranking, view, this.labels);
		}
		const hits = root.querySelector<HTMLElement>('[data-live="hits"]');
		if (hits && snapshot) {
			renderHits(hits, snapshot.hits, view, this.labels, HITS_SHOWN);
		}
		root.querySelector<HTMLElement>('[data-live="partial"]')?.classList.toggle('d-none', !view?.partial);
		this.renderClock(root);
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
