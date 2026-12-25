/**
 * What the live screens read out of a view, apart from how they draw it: the gate screen (`liveRender.ts`) and the
 * operator panel of the Vue page (`AppLivePanel`) share these, so that a game reads the same on both.
 */
import type {LivePlayer, LiveView} from './liveFeed';

export function playerName(player: { name: string, vest: number }): string {
	return player.name !== '' ? player.name : `#${player.vest}`;
}

/** A score as the live screens write it, with a real minus sign. */
export function scoreText(score: number | null): string {
	if (score === null) {
		return '';
	}
	return `${score < 0 ? '−' : ''}${Math.abs(score).toLocaleString('cs-CZ')}`;
}

export interface TeamStanding {
	team: number,
	name: string,
	/** Null when the rules are not known: the teams compare by hits. */
	score: number | null,
	hits: number,
	/** The team's part of the strongest one, 0 to 1: the length of its bar. */
	share: number,
}

export function teamStandings(view: LiveView | null): TeamStanding[] {
	const teams = view?.teams ?? [];
	const value = (team: { score: number | null, hits: number }) => team.score ?? team.hits;
	const top = Math.max(1, ...teams.map(value));
	return teams.map(({team, name, score, hits}) => ({team, name, score, hits, share: Math.max(0, value({score, hits}) / top)}));
}

/** The hidden end of a game shows the teams' names only, unless it shows the picture frozen before it. */
export function teamNumbersHidden(view: LiveView | null): boolean {
	return Boolean(view?.hidden && !view.frozen);
}

export type LiveWarning =
	| { kind: 'interrupted' | 'unscored' }
	| { kind: 'incomplete', since: string };

/**
 * What the reader of the numbers has to know: the feed is interrupted, the counts are incomplete, or there is no score.
 * @param interrupted The screen has not heard from LAC (the view says the same of the agent)
 */
export function liveWarnings(view: LiveView | null, interrupted: boolean): LiveWarning[] {
	const warnings: LiveWarning[] = [];
	if (interrupted || view?.interrupted) {
		warnings.push({kind: 'interrupted'});
	}
	if (view?.incompleteSince) {
		warnings.push({kind: 'incomplete', since: view.incompleteSince});
	}
	if (view && view.unscored !== null && view.players.length > 0) {
		warnings.push({kind: 'unscored'});
	}
	return warnings;
}

/** The light of a ranking row after a change: a hit landed, or (on the operator panel) a hit taken. */
export function rankHighlight(before: LivePlayer | null, player: LivePlayer, showDeaths: boolean): 'scored' | 'was-hit' | null {
	if (before === null) {
		return null;
	}
	if (player.hits > before.hits) {
		return 'scored';
	}
	return showDeaths && player.deaths > before.deaths ? 'was-hit' : null;
}

/** The game a view belongs to: rows of another game never light up or move. */
export function gameKey(view: LiveView | null): string {
	return view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
}

/** How long a ranking row stays lit. */
export const HIGHLIGHT_MS = 700;
