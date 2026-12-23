import type {LiveHit, LivePlayer, LiveTeam, LiveView} from './liveFeed';
import {LiveLabels, playerName, powerKind} from './liveRender';

/** What the live screen announces in place of the tip at the bottom of the gate, and writes into the hit log. */
export interface LiveNotice {
	text: string,
	/** Colour of the team the notice is about; null for the accent colour */
	team: number | null,
	kind: 'lead' | 'closing' | 'streak' | 'ended' | 'lastMinute' | 'shield' | 'stealth' | 'spy' | 'blast' | 'power' | 'bonus' | 'base',
	/** Game time (seconds since the start) and sequence of the hit that made the news */
	t: number,
	seq: number,
	/** The pickup the notice tells of, so that one for a whole team shows as one row ({@see groupTeamPickups}) */
	pickup?: { vest: number, type: string, at: number, pod: number | null },
}

/** The hit a notice is dated by */
type When = Pick<LiveHit, 't' | 'seq'>;

/** Streaks that are announced when reached */
const STREAKS = [5, 10, 15, 20, 30];
/** The end of a streak of at least this many hits is announced */
const ENDED_FROM = 5;
/** A team is closing in when its gap falls to this share of the largest one since the last announcement… */
const CLOSING_SHARE = 1 / 3;
/** …which was at least this many points */
const CLOSING_FROM = 500;
const LAST_MINUTE_SECONDS = 60;

/** Whether the pack of the vest plays in the team of the player; a solo game has no teams. */
function teammate(view: LiveView, player: LivePlayer, vest: number): boolean {
	return view.teams.length > 0 && view.players.some(other => other.vest === vest && other.team === player.team);
}

/**
 * Compares each view of a game with the one before. The first view of a game announces nothing, and nothing is
 * announced during the hidden end.
 */
export class LiveNoticeWatcher {
	private game = '';
	private streaks = new Map<number, number>();
	/** The power each pack showed last, by its start */
	private powers = new Map<number, string>();
	/** The last lives taken that are written */
	private lifeSeq = 0;
	private leader: number | null = null;
	private leadingTeam: number | null = null;
	private largestGap = 0;
	private lastMinute = false;
	private lastSeq = 0;
	private latest: When = {t: 0, seq: 0};

	update(view: LiveView | null, remainingSeconds: number | null, labels: LiveLabels, hits: LiveHit[]): LiveNotice[] {
		const game = view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
		const first = game !== this.game;
		if (first) {
			this.game = game;
			this.streaks.clear();
			this.powers.clear();
			this.lifeSeq = view?.lives?.at(-1)?.seq ?? 0;
			this.leader = null;
			this.leadingTeam = null;
			this.largestGap = 0;
			this.lastMinute = remainingSeconds !== null && remainingSeconds <= LAST_MINUTE_SECONDS;
			this.lastSeq = 0;
			this.latest = {t: 0, seq: 0};
		}
		const news = hits.filter(hit => hit.seq > this.lastSeq);
		this.lastSeq = hits.at(-1)?.seq ?? this.lastSeq;
		for (const hit of news) {
			if (hit.t >= this.latest.t) {
				this.latest = hit;
			}
		}
		const {t, seq} = this.latest;
		if (view === null || view.hidden || view.phase !== 'playing') {
			return [];
		}
		const notices: LiveNotice[] = [];

		if (!this.lastMinute && remainingSeconds !== null && remainingSeconds <= LAST_MINUTE_SECONDS && remainingSeconds > 0) {
			this.lastMinute = true;
			const at = view.lengthSeconds === null ? t : view.lengthSeconds - LAST_MINUTE_SECONDS;
			notices.push({text: labels['notice.lastMinute'] ?? '', team: null, kind: 'lastMinute', t: at, seq});
		}

		this.teams(view.teams, labels, notices, {t, seq});

		// The lead changes only by getting ahead, not by a tie that reorders the list.
		const best = view.players.reduce<LivePlayer | null>(
			(top, player) => player.score !== null && (top === null || player.score > top.score!) ? player : top,
			null,
		);
		if (best !== null && best.score! > 0) {
			const current = view.players.find(player => player.vest === this.leader);
			if (current === undefined || best.score! > (current.score ?? 0)) {
				if (this.leader !== null && best.vest !== this.leader) {
					notices.push({text: `${playerName(best)} ${labels['notice.lead'] ?? ''}`, team: best.team, kind: 'lead', t, seq});
				}
				this.leader = best.vest;
			}
		}

		// A base hit: the pod takes lives from a team (or a pack), the amount only where its profile proves it.
		for (const life of view.lives ?? []) {
			if (life.seq <= this.lifeSeq) {
				continue;
			}
			this.lifeSeq = life.seq;
			const player = view.players.find(one => one.vest === life.vest);
			const team = life.team ?? player?.team ?? null;
			const name = life.team === null
				? (player ? playerName(player) : '')
				: view.teams.find(one => one.team === life.team)?.name ?? '';
			const taken = life.taken === null ? '' : `−${life.taken} ${labels['lives'] ?? ''}`;
			const what = life.team === null
				? taken || (labels['livesTaken'] ?? '')
				: [labels['base.hit'] ?? '', taken].filter(Boolean).join(', ');
			notices.push({text: `${name}: ${what}`, team, kind: 'base', t: life.t, seq});
		}

		for (const player of view.players) {
			const power = player.power ?? null;
			const since = power === null ? '' : `${power.type}@${power.since}`;
			const had = this.powers.get(player.vest);
			this.powers.set(player.vest, since);
			const before = this.streaks.get(player.vest);
			this.streaks.set(player.vest, player.streak);
			if (before === undefined) {
				continue;
			}
			// A power picked up (also the same one again) is written into the hit log; its end is not.
			if (power !== null && had !== since) {
				const kind = powerKind(power.type);
				const name = labels[`power.${power.type}`] ?? power.type;
				notices.push({
					text: `${playerName(player)}: ${name}`,
					team: player.team,
					kind,
					// A pickup the agent tells of late stands at its own time.
					t: power.t ?? t,
					seq,
					pickup: {vest: player.vest, type: power.type, at: Date.parse(power.since), pod: power.pod ?? null},
				});
			}
			if (before >= ENDED_FROM && player.streak < before) {
				// The streak ended at the first new hit on the player, or at a hit of theirs on a teammate, which nobody
				// else is named for.
				const hit = news
					.filter(one => one.target === player.vest || (one.shooter === player.vest && teammate(view, player, one.target)))
					.sort((a, b) => a.t - b.t || a.seq - b.seq)[0];
				const shooter = hit?.target === player.vest ? view.players.find(other => other.vest === hit.shooter) : undefined;
				if (shooter) {
					const verb = labels[shooter.gender === 'f' ? 'notice.ended.f' : 'notice.ended.m'] ?? '';
					notices.push({
						// A name without a certain genitive follows a colon.
						text: player.genitive
							? `${playerName(shooter)} ${verb} ${player.genitive}`
							: `${playerName(shooter)} ${verb}: ${playerName(player)}`,
						team: shooter.team,
						kind: 'ended',
						t: hit!.t,
						seq: hit!.seq,
					});
				}
			}
			if (STREAKS.some(mark => before < mark && player.streak >= mark)) {
				const made = news.findLast(one => one.shooter === player.vest) ?? {t, seq};
				notices.push({
					text: `${playerName(player)}: ${labels['notice.streak'] ?? ''} ${player.streak}`,
					team: player.team,
					kind: 'streak',
					t: made.t,
					seq: made.seq,
				});
			}
		}
		return first ? [] : notices;
	}

	private teams(teams: LiveTeam[], labels: LiveLabels, notices: LiveNotice[], when: When): void {
		if (teams.length < 2 || teams[0].score === null) {
			return;
		}
		const ahead = teams.find(team => team.team === this.leadingTeam);
		if (ahead === undefined || teams[0].score > (ahead.score ?? 0)) {
			if (this.leadingTeam !== null && teams[0].team !== this.leadingTeam) {
				notices.push({text: `${teams[0].name} ${labels['notice.lead'] ?? ''}`, team: teams[0].team, kind: 'lead', ...when});
				this.largestGap = 0;
			}
			this.leadingTeam = teams[0].team;
		}
		const chaser = teams.find(team => team.team !== this.leadingTeam);
		const leading = teams.find(team => team.team === this.leadingTeam);
		if (!chaser || !leading) {
			return;
		}
		const gap = leading.score! - (chaser.score ?? 0);
		if (this.largestGap >= CLOSING_FROM && gap > 0 && gap <= this.largestGap * CLOSING_SHARE) {
			notices.push({text: `${chaser.name} ${labels['notice.closing'] ?? ''}`, team: chaser.team, kind: 'closing', ...when});
			this.largestGap = gap;
		}
		this.largestGap = Math.max(this.largestGap, gap);
	}
}

const STORE = 'lac-live-events';

/**
 * The notices of the running game, for the hit log. LAC keeps none, so they stay in the tab: a reload of the page shows
 * them again, what happened while no screen was open is not told.
 */
export class LiveEventLog {
	private game = '';
	private events: LiveNotice[] = [];

	/** The notices of the game of the view, with the new ones added. */
	add(view: LiveView | null, news: LiveNotice[]): LiveNotice[] {
		const game = view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
		if (game !== this.game) {
			this.game = game;
			const stored = JSON.parse(sessionStorage.getItem(STORE) ?? 'null') as { game: string, events: LiveNotice[] } | null;
			this.events = stored?.game === game ? stored.events : [];
		}
		if (news.length > 0) {
			this.events.push(...news);
			sessionStorage.setItem(STORE, JSON.stringify({game, events: this.events}));
		}
		return this.events;
	}
}
