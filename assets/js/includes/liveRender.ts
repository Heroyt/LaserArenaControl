import {formatClock, LiveHit, LivePlayer, LiveSnapshot, LiveTeam, LiveView} from './liveFeed';

/** The translated texts of the live screens, handed over by the server (`LiveLabels`). */
export type LiveLabels = Record<string, string>;

export function readLabels(element: HTMLElement): LiveLabels {
	try {
		return JSON.parse(element.dataset.labels ?? '{}') as LiveLabels;
	} catch {
		return {};
	}
}

export function phaseLabel(view: LiveView | null, labels: LiveLabels): string {
	return labels[`phase.${view?.phase ?? 'none'}`] ?? labels['phase.none'] ?? '';
}

export function clockLabel(kind: 'remaining' | 'startsIn', labels: LiveLabels): string {
	return labels[kind] ?? '';
}

function setText(element: Element, text: string): void {
	if (element.textContent !== text) {
		element.textContent = text;
	}
}

function playerNames(view: LiveView): Map<number, { name: string, team: number }> {
	return new Map(view.players.map(player => [player.vest, {name: player.name, team: player.team}]));
}

/** A score as the live screens write it: with `~`, because not every hit arrives. */
export function approximate(score: number | null): string {
	if (score === null) {
		return '';
	}
	// A minus right after the tilde reads as a second tilde: a thin space keeps them apart.
	const sign = score < 0 ? '\u202f−' : '';
	return `~${sign}${Math.abs(score).toLocaleString('cs-CZ')}`;
}

const LALIGA_USER = 'https://laserliga.cz/user/';
const FLASH_MS = 700;
/** A streak is shown from this many hits on */
const STREAK_SHOWN = 3;
/** Streaks that are announced when reached */
const STREAK_ANNOUNCED = [5, 10, 15, 20, 30];
const MOVE_MS = 400;

interface Row {
	element: HTMLLIElement,
	player: LivePlayer | null,
}

/** The rows of a ranking list by vest: they stay while the order changes, so that they can move and flash. */
const rankingRows = new WeakMap<HTMLElement, Map<number, Row>>();

function part(parent: HTMLElement, tag: string, className: string): HTMLElement {
	const element = document.createElement(tag);
	element.className = className;
	parent.append(element);
	return element;
}

/** A picture from LaserLiga: without internet (or without a picture) it leaves an empty place, not a broken image. */
function picture(parent: HTMLElement, className: string, src: string, alt: string): void {
	const image = document.createElement('img');
	image.className = className;
	image.alt = alt;
	image.addEventListener('error', () => image.style.visibility = 'hidden');
	image.src = src;
	parent.append(image);
}

function createRow(player: LivePlayer, pictures: boolean): HTMLLIElement {
	const item = document.createElement('li');
	item.className = 'live-rank';
	part(item, 'span', 'live-rank-position');
	const avatar = part(item, 'span', 'live-rank-avatar');
	part(item, 'span', 'live-rank-name');
	part(item, 'span', 'live-rank-streak');
	const title = part(item, 'span', 'live-rank-title');
	part(item, 'span', 'live-rank-hits');
	part(item, 'span', 'live-rank-deaths');
	part(item, 'span', 'live-rank-score');
	if (pictures && player.code) {
		const url = LALIGA_USER + encodeURIComponent(player.code);
		picture(avatar, 'player-avatar', `${url}/avatar`, '');
		picture(title, 'title', `${url}/title/svg`, '');
	}
	return item;
}

function fillRow(row: Row, player: LivePlayer, view: LiveView, labels: LiveLabels, index: number): void {
	const cell = (name: string) => row.element.querySelector<HTMLElement>(`.live-rank-${name}`)!;
	const position = cell('position');
	const positionClass = `live-rank-position text-bg-team-${view.systemType}-${player.team}`;
	if (position.className !== positionClass) {
		position.className = positionClass;
	}
	setText(position, String(player.position ?? index + 1));
	setText(cell('name'), player.name !== '' ? player.name : `#${player.vest}`);
	// A finished game has no running streak.
	setText(cell('streak'), view.phase === 'playing' && player.streak >= STREAK_SHOWN ? `${labels['streak'] ?? ''} ${player.streak}` : '');
	setText(cell('hits'), String(player.hits));
	setText(cell('deaths'), String(player.deaths));
	setText(cell('score'), approximate(player.score));

	const before = row.player;
	if (before !== null) {
		const flash = player.hits > before.hits ? 'scored' : player.deaths > before.deaths ? 'was-hit' : null;
		if (flash !== null) {
			row.element.classList.remove('scored', 'was-hit');
			row.element.classList.add(flash);
			window.setTimeout(() => row.element.classList.remove(flash), FLASH_MS);
		}
	}
	row.player = player;
}

/**
 * Draw the players in their order, with hits, deaths and the approximate score.
 * @param pictures Show the LaserLiga avatar and title of known players
 */
export function renderRanking(list: HTMLElement, view: LiveView | null, labels: LiveLabels, pictures: boolean = false): void {
	const players = view?.players ?? [];
	const game = view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
	let rows = rankingRows.get(list);
	if (rows === undefined || list.dataset.game !== game) {
		rows = new Map();
		rankingRows.set(list, rows);
		list.dataset.game = game;
		list.replaceChildren();
	}

	if (view === null || players.length === 0) {
		if (list.querySelector('.live-empty') === null) {
			rows.clear();
			const empty = document.createElement('li');
			empty.className = 'live-empty';
			empty.textContent = labels['noRanking'] ?? '';
			list.replaceChildren(empty);
		}
		return;
	}
	list.querySelector('.live-empty')?.remove();

	const tops = new Map<number, number>();
	rows.forEach((row, vest) => tops.set(vest, row.element.offsetTop));

	const present = new Set<number>();
	players.forEach((player, index) => {
		present.add(player.vest);
		let row = rows.get(player.vest);
		// The account of a player may be known only after the row is there.
		if (row === undefined || (pictures && row.player !== null && row.player.code !== player.code)) {
			row?.element.remove();
			row = {element: createRow(player, pictures), player: null};
			rows.set(player.vest, row);
		}
		fillRow(row, player, view, labels, index);
		if (list.children[index] !== row.element) {
			list.insertBefore(row.element, list.children[index] ?? null);
		}
	});
	rows.forEach((row, vest) => {
		if (!present.has(vest)) {
			row.element.remove();
			rows.delete(vest);
		}
	});

	tops.forEach((top, vest) => {
		const element = rows.get(vest)?.element;
		if (element && element.offsetTop !== top) {
			element.animate(
				[{transform: `translateY(${top - element.offsetTop}px)`}, {transform: 'translateY(0)'}],
				{duration: MOVE_MS, easing: 'ease'},
			);
		}
	});
}

/**
 * The message of a streak reached since the last drawing, e.g. "Alfa: 10 hits without being hit", or null. The first
 * drawing of a game announces nothing.
 */
export function streakMessage(known: Map<number, number>, view: LiveView | null, labels: LiveLabels): string | null {
	let message: string | null = null;
	for (const player of view?.players ?? []) {
		const before = known.get(player.vest);
		known.set(player.vest, player.streak);
		if (before === undefined || view?.phase !== 'playing') {
			continue;
		}
		if (STREAK_ANNOUNCED.some(mark => before < mark && player.streak >= mark)) {
			message = `${player.name !== '' ? player.name : `#${player.vest}`}: ${player.streak} ${labels['streakMessage'] ?? ''}`;
		}
	}
	return message;
}

/** The teams with their approximate scores (hits while the score is unknown) and how far apart they are. */
export function renderTeams(box: HTMLElement, view: LiveView | null, labels: LiveLabels): void {
	const teams = view?.teams ?? [];
	box.classList.toggle('d-none', teams.length === 0);
	const signature = `${view?.systemType ?? ''}|${view?.hidden}|${JSON.stringify(teams)}`;
	if (box.dataset.signature === signature) {
		return;
	}
	box.dataset.signature = signature;

	const value = (team: LiveTeam) => team.score ?? team.hits;
	const top = Math.max(1, ...teams.map(value));
	const gap = (team: LiveTeam, index: number): string => {
		if (teams.length < 2) {
			return '';
		}
		const difference = index === 0 ? value(team) - value(teams[1]) : value(teams[0]) - value(team);
		if (difference === 0) {
			return labels['level'] ?? '';
		}
		const sign = team.score === null ? '' : '~';
		return `${labels[index === 0 ? 'lead' : 'behind'] ?? ''} ${sign}${difference.toLocaleString('cs-CZ')}`;
	};

	box.replaceChildren(...teams.map((team, index) => {
		const item = document.createElement('div');
		item.className = `live-team text-bg-team-${view?.systemType}-${team.team}`;
		part(item, 'span', 'live-team-name').textContent = team.name;
		if (view?.hidden) {
			return item;
		}
		// Without the rules the teams compare by hits, and say so.
		part(item, 'span', 'live-team-score').textContent = team.score === null
			? `${labels['hitsColumn'] ?? ''}: ${team.hits}`
			: approximate(team.score);
		part(item, 'span', 'live-team-gap').textContent = gap(team, index);
		part(item, 'span', 'live-team-bar').style.width = `${Math.max(0, value(team) / top * 100)}%`;
		return item;
	}));
}

/**
 * What the reader of the numbers has to know: the feed is interrupted, the counts are incomplete, or there is no score.
 * @param interrupted The screen has not heard from LAC (the view says the same of the agent)
 */
export function renderWarnings(box: HTMLElement, view: LiveView | null, labels: LiveLabels, interrupted: boolean): void {
	const warnings: [string, string][] = [];
	if (interrupted || view?.interrupted) {
		warnings.push(['interrupted', labels['interrupted'] ?? '']);
	}
	if (view?.incompleteSince) {
		warnings.push(['incomplete', `${labels['incomplete'] ?? ''} ${view.incompleteSince}`]);
	}
	if (view && view.unscored !== null && view.players.length > 0) {
		warnings.push(['unscored', labels['unscored'] ?? '']);
	}
	const signature = JSON.stringify(warnings);
	if (box.dataset.signature === signature) {
		return;
	}
	box.dataset.signature = signature;
	box.replaceChildren(...warnings.map(([kind, text]) => {
		const element = document.createElement('div');
		element.className = `live-warning live-warning-${kind}`;
		element.textContent = text;
		return element;
	}));
}

/**
 * Draw the latest hits, newest first: who hit whom, by name when the ranking knows the vest.
 */
export function renderHits(list: HTMLElement, hits: LiveHit[], view: LiveView | null, labels: LiveLabels, max: number): void {
	const latest = hits.slice(-max).reverse();
	const signature = `${view?.systemType ?? ''}|${latest.map(hit => hit.seq).join(',')}|${view?.players.length ?? 0}`;
	if (list.dataset.signature === signature) {
		return;
	}
	list.dataset.signature = signature;

	if (latest.length === 0) {
		const empty = document.createElement('li');
		empty.className = 'live-empty';
		empty.textContent = labels['noHits'] ?? '';
		list.replaceChildren(empty);
		return;
	}

	const names = view ? playerNames(view) : new Map<number, { name: string, team: number }>();
	// Hits newer than the last drawing flash; the first drawing does not.
	const known = Number(list.dataset.lastSeq ?? Infinity);
	list.dataset.lastSeq = String(latest[0].seq);
	const person = (vest: number, team: number | null): HTMLElement => {
		const known = names.get(vest);
		const element = document.createElement('span');
		element.className = 'live-hit-player';
		const teamIndex = known?.team ?? team;
		if (teamIndex !== null && view) {
			element.classList.add(`text-bg-team-${view.systemType}-${teamIndex}`);
		}
		element.textContent = known?.name !== undefined && known.name !== '' ? known.name : `#${vest}`;
		return element;
	};

	list.replaceChildren(...latest.map(hit => {
		const item = document.createElement('li');
		item.className = hit.seq > known ? 'live-hit live-hit-new' : 'live-hit';
		const time = document.createElement('span');
		time.className = 'live-hit-time';
		time.textContent = hit.t < 0 ? '-' + formatClock(-hit.t) : formatClock(hit.t);
		const arrow = document.createElement('span');
		arrow.className = 'live-hit-arrow';
		arrow.textContent = '→';
		item.append(time, person(hit.shooter, null), arrow, person(hit.target, hit.targetTeam));
		return item;
	}));
}

export function renderPhase(element: HTMLElement, snapshot: LiveSnapshot | null, labels: LiveLabels): void {
	const view = snapshot?.view ?? null;
	setText(element, phaseLabel(view, labels));
	element.dataset.phase = view?.phase ?? 'none';
}
