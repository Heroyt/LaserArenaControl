import DefaultScreen from './defaultScreen';
import GateScreen from './gateScreen';
import {clockSeconds, formatClock, LiveSnapshot, HubLiveSource, LiveSource} from '../includes/liveFeed';
import {takeReloadTurn} from '../includes/reloadPause';
import {
	clockLabel,
	LiveIcons,
	LiveLabels,
	readIcons,
	readLabels,
	renderHits,
	renderPhase,
	renderRanking,
	renderTeams,
	renderWarnings,
	TWO_COLUMNS_FROM,
} from '../includes/liveRender';
import {LiveEventLog, LiveNotice, LiveNoticeWatcher} from '../includes/liveNotices';
import {groupTeamPickups} from '../includes/liveTeamPickups';

/** Event that asks the gate (`pages/gate.ts`) to load the screen that fits the state of the game now. */
const GATE_RELOAD_REQUEST = 'gate-reload-request';

const HITS_SHOWN = 40;
/** No answer of LAC for this long: what the screen shows is not live. */
const SILENCE_MS = 10_000;
/** A notice stands in place of the tip this long. */
const NOTICE_MS = 4000;
/** The fading of a notice; matches `.live-notice` */
const NOTICE_FADE_MS = 300;
/** Notices waiting for the bar; an older one gives way to a newer one. */
const NOTICES_WAITING = 3;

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
	private icons?: LiveIcons;
	private startedAt = 0;
	private readonly notices = new LiveNoticeWatcher();
	private readonly eventLog = new LiveEventLog();
	/** The notices of the game, as the hit log shows them */
	private events: LiveNotice[] = [];
	private waiting: LiveNotice[] = [];
	private notice: HTMLElement | null = null;
	private noticeTimer: ReturnType<typeof setTimeout> | null = null;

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
		this.icons = readIcons(root);
		// A screen opened by hand (a TV, a tablet) goes full screen on a double click.
		root.parentElement?.addEventListener('dblclick', () => {
			void (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.());
		});
		this.startedAt = performance.now();
		this.source = this.createSource(systemId);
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

	/** Where the live state comes from. */
	protected createSource(systemId: number): LiveSource {
		return new HubLiveSource(systemId, {intervalMs: 1000, withHits: true});
	}

	/** From this many players on the ranking has two columns. */
	protected twoColumnsFrom(): number {
		return TWO_COLUMNS_FROM;
	}

	private stop(): void {
		this.source?.stop();
		this.source = null;
		if (this.clockTimer !== null) {
			clearInterval(this.clockTimer);
			this.clockTimer = null;
		}
		this.waiting = [];
		this.clearNotice();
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
		// A frozen picture is drawn first and blurred then, so that it fades into the blur.
		root.classList.toggle('live-frozen', view?.frozen ?? false);
		root.classList.toggle('live-secret', view?.hidden ?? false);
		const ranking = root.querySelector<HTMLElement>('[data-live="ranking"]');
		if (ranking) {
			renderRanking(ranking, view, this.labels, {
				gate: true,
				icons: this.icons,
				twoColumnsFrom: this.twoColumnsFrom(),
				receivedAt: snapshot?.receivedAt,
			});
		}
		this.announce();
		const teams = root.querySelector<HTMLElement>('[data-live="teams"]');
		if (teams) {
			renderTeams(teams, view, this.labels, this.icons);
		}
		const hits = root.querySelector<HTMLElement>('[data-live="hits"]');
		if (hits && snapshot) {
			renderHits(
				hits, snapshot.hits, view, this.labels, HITS_SHOWN, groupTeamPickups(this.events, view, this.labels), this.icons,
			);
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
		this.renderSurprise(root);
		this.renderFreshness(root);
		this.renderClock(root);
	}

	/** The box over the hidden end: once the game is over, only the results are awaited. */
	private renderSurprise(root: HTMLElement): void {
		const view = this.snapshot?.view ?? null;
		const over = view !== null && (view.phase !== 'playing' || view.remainingSeconds === 0);
		const title = root.querySelector('[data-live="surprise-title"]');
		const text = root.querySelector('[data-live="surprise-text"]');
		if (title && text) {
			title.textContent = this.labels[over ? 'hiddenOver' : 'hidden'] ?? '';
			text.textContent = over ? '' : this.labels['hiddenText'] ?? '';
		}
	}

	/** What happened since the last view goes to the bar of the tips; the hidden end says nothing. */
	private announce(): void {
		const view = this.snapshot?.view ?? null;
		const clock = this.snapshot ? clockSeconds(this.snapshot) : null;
		const news = this.notices.update(
			view,
			clock?.kind === 'remaining' ? Math.ceil(clock.seconds) : null,
			this.labels,
			this.snapshot?.hits ?? [],
		);
		this.events = this.eventLog.add(view, news);
		if (view === null || view.hidden || view.phase !== 'playing') {
			this.waiting = [];
			this.clearNotice(view?.hidden ?? false);
			return;
		}
		// Powers stand in the hit log and on the rows only.
		const announced = news.filter(one => !['shield', 'stealth', 'spy', 'blast', 'power', 'bonus', 'base'].includes(one.kind));
		this.waiting = [...this.waiting, ...announced].slice(-NOTICES_WAITING);
		if (this.noticeTimer === null) {
			this.showNotice();
		}
	}

	private showNotice(): void {
		const bar = document.querySelector<HTMLElement>('.tip');
		const next = bar ? this.waiting.shift() : undefined;
		if (!bar || !next) {
			return;
		}
		const view = this.snapshot?.view ?? null;
		const element = document.createElement('span');
		element.className = next.team === null || view === null
			? 'live-notice'
			: `live-notice text-bg-team-${view.systemType}-${next.team}`;
		element.setAttribute('role', 'status');
		element.textContent = next.text;
		// One in the bar at a time, also one a screen before this one left there.
		bar.querySelectorAll('.live-notice').forEach(old => old.remove());
		bar.append(element);
		this.notice = element;
		// The notice goes by its own time, also when the screen that showed it is gone by then.
		setTimeout(() => {
			element.classList.add('live-notice-out');
			setTimeout(() => element.remove(), NOTICE_FADE_MS);
		}, NOTICE_MS);
		this.noticeTimer = setTimeout(() => {
			this.noticeTimer = null;
			this.showNotice();
		}, NOTICE_MS + NOTICE_FADE_MS);
	}

	/**
	 * No further notice is shown. The one in the bar stays for the rest of its own time, unless it has to go `now`: in
	 * the hidden end it would still tell who leads.
	 */
	private clearNotice(now = false): void {
		if (this.noticeTimer !== null) {
			clearTimeout(this.noticeTimer);
			this.noticeTimer = null;
		}
		if (now) {
			this.notice?.remove();
		}
		this.notice = null;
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
		// The timer alone says enough; only the countdown to a start needs words.
		label.textContent = clock.kind === 'startsIn' ? clockLabel(clock.kind, this.labels) : '';
		time.textContent = formatClock(clock.seconds);
		time.classList.toggle('live-clock-low', clock.kind === 'remaining' && clock.seconds <= 60 && clock.seconds > 0);
	}

	/**
	 * The game is over (`over`, `results`) or gone for the screens (the console is idle again, the feed went quiet): ask
	 * the gate for the screen that fits now, at most once in a while, also across the screens it loads. After an import
	 * the gate reloads on its own event; this is the way out when that is missed. A game that is still being played
	 * (`entry`, `playing`) is left alone.
	 */
	private reloadWhenOver(snapshot: LiveSnapshot): void {
		const view = snapshot.view;
		if (view?.shown && view.phase !== 'over' && view.phase !== 'results') {
			return;
		}
		if (!takeReloadTurn(Date.now())) {
			return;
		}
		document.dispatchEvent(new CustomEvent(GATE_RELOAD_REQUEST));
	}
}
