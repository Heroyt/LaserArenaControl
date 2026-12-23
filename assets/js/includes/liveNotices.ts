import type {LiveHit, LivePlayer, LiveTeam, LiveView} from './liveFeed';
import {LiveLabels, playerName} from './liveRender';

/** What the live screen announces in place of the tip at the bottom of the gate. */
export interface LiveNotice {
	text: string,
	/** Colour of the team the notice is about; null for the accent colour */
	team: number | null,
}

/** Streaks that are announced when reached */
const STREAKS = [5, 10, 15, 20, 30];
/** The end of a streak of at least this many hits is announced */
const ENDED_FROM = 5;
/** A team is closing in when its gap falls to this share of the largest one since the last announcement… */
const CLOSING_SHARE = 1 / 3;
/** …which was at least this many points */
const CLOSING_FROM = 500;
const LAST_MINUTE_SECONDS = 60;

/**
 * Compares each view of a game with the one before. The first view of a game announces nothing, and nothing is
 * announced during the hidden end.
 */
export class LiveNoticeWatcher {
	private game = '';
	private streaks = new Map<number, number>();
	private leader: number | null = null;
	private leadingTeam: number | null = null;
	private largestGap = 0;
	private lastMinute = false;
	private lastSeq = 0;

	update(view: LiveView | null, remainingSeconds: number | null, labels: LiveLabels, hits: LiveHit[]): LiveNotice[] {
		const game = view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
		const first = game !== this.game;
		if (first) {
			this.game = game;
			this.streaks.clear();
			this.leader = null;
			this.leadingTeam = null;
			this.largestGap = 0;
			this.lastMinute = remainingSeconds !== null && remainingSeconds <= LAST_MINUTE_SECONDS;
			this.lastSeq = 0;
		}
		const news = hits.filter(hit => hit.seq > this.lastSeq);
		this.lastSeq = hits.at(-1)?.seq ?? this.lastSeq;
		if (view === null || view.hidden || view.phase !== 'playing') {
			return [];
		}
		const notices: LiveNotice[] = [];

		if (!this.lastMinute && remainingSeconds !== null && remainingSeconds <= LAST_MINUTE_SECONDS && remainingSeconds > 0) {
			this.lastMinute = true;
			notices.push({text: labels['notice.lastMinute'] ?? '', team: null});
		}

		this.teams(view.teams, labels, notices);

		// The lead changes only by getting ahead, not by a tie that reorders the list.
		const best = view.players.reduce<LivePlayer | null>(
			(top, player) => player.score !== null && (top === null || player.score > top.score!) ? player : top,
			null,
		);
		if (best !== null && best.score! > 0) {
			const current = view.players.find(player => player.vest === this.leader);
			if (current === undefined || best.score! > (current.score ?? 0)) {
				if (this.leader !== null && best.vest !== this.leader) {
					notices.push({text: `${playerName(best)} ${labels['notice.lead'] ?? ''}`, team: best.team});
				}
				this.leader = best.vest;
			}
		}

		for (const player of view.players) {
			const before = this.streaks.get(player.vest);
			this.streaks.set(player.vest, player.streak);
			if (before === undefined) {
				continue;
			}
			if (before >= ENDED_FROM && player.streak < before) {
				const hit = news.findLast(one => one.target === player.vest);
				const shooter = view.players.find(other => other.vest === hit?.shooter);
				if (shooter) {
					const verb = labels[shooter.gender === 'f' ? 'notice.ended.f' : 'notice.ended.m'] ?? '';
					notices.push({
						text: `${playerName(shooter)} ${verb} ${player.genitive || playerName(player)}`,
						team: shooter.team,
					});
				}
			}
			if (STREAKS.some(mark => before < mark && player.streak >= mark)) {
				notices.push({
					text: `${playerName(player)}: ${labels['notice.streak'] ?? ''} ${player.streak}`,
					team: player.team,
				});
			}
		}
		return first ? [] : notices;
	}

	private teams(teams: LiveTeam[], labels: LiveLabels, notices: LiveNotice[]): void {
		if (teams.length < 2 || teams[0].score === null) {
			return;
		}
		const ahead = teams.find(team => team.team === this.leadingTeam);
		if (ahead === undefined || teams[0].score > (ahead.score ?? 0)) {
			if (this.leadingTeam !== null && teams[0].team !== this.leadingTeam) {
				notices.push({text: `${teams[0].name} ${labels['notice.lead'] ?? ''}`, team: teams[0].team});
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
			notices.push({text: `${chaser.name} ${labels['notice.closing'] ?? ''}`, team: chaser.team});
			this.largestGap = gap;
		}
		this.largestGap = Math.max(this.largestGap, gap);
	}
}
