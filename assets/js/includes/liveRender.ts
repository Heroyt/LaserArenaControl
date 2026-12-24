import {formatClock, LiveHit, LivePlayer, LiveSnapshot, LiveTeam, LiveView} from './liveFeed';
import type {LiveNotice} from './liveNotices';
import {takeFlashes} from './liveFlashes';
import {logFlashes, logKey} from './liveLog';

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

function setClass(element: Element, className: string): void {
	if (element.className !== className) {
		element.className = className;
	}
}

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

const LALIGA_USER = 'https://laserliga.cz/user/';
const HIGHLIGHT_MS = 700;
/**
 * Icons of the powers of the packs; `power` for one the screens do not know, `bonus` for a pickup whose power the
 * agent could not tell (`unknown`).
 */
const POWER_ICONS = ['shield', 'stealth', 'spy', 'blast', 'power', 'bonus'] as const;
/** A streak is shown from this many hits on */
const STREAK_SHOWN = 3;
/** The flame grows at these streaks */
const STREAK_TIERS = [3, 5, 10, 20];
const MOVE_MS = 400;
/** A death with less left than this is over before it can be seen (and its flashes would crowd each other) */
const DEAD_MIN_MS = 1500;
/** Units from here on are the console's mines, not packs; matches `LiveScores::FIRST_MINE` */
const FIRST_MINE = 53;
/** How long the flashes of a respawn take; matches `live-respawn` in the gate's styles */
const RESPAWN_MS = 100;
/** How long the flash of a hit takes; matches `live-hit-flash` */
const HIT_FLASH_MS = 400;

interface Row {
	element: HTMLLIElement,
	player: LivePlayer | null,
	/** The hit the row last reacted to */
	hitAt: string | null,
	/** The end of the running death (or of the flashes after it) */
	timer: number | null,
	/** The end of the running power, when it has a time */
	powerTimer: number | null,
	/** `performance.now()` of the last respawn */
	respawnedAt: number,
	/** The end of the light of a scorer */
	highlightTimer: number | null,
}

/** The rows of a ranking list by vest: they stay while the order changes, so that they can move and flash. */
const rankingRows = new WeakMap<HTMLElement, Map<number, Row>>();

function part(parent: HTMLElement, tag: string, className: string): HTMLElement {
	const element = document.createElement(tag);
	element.className = className;
	parent.append(element);
	return element;
}

/** The icons of the gate's results, drawn by the server's helpers; the staff panel has headers instead. */
export type LiveIcons = Record<'hits' | 'deaths' | 'score' | LiveNotice['kind'], DocumentFragment>;

export function readIcons(element: HTMLElement): LiveIcons {
	const names = ['hits', 'deaths', 'score', 'lead', 'closing', 'streak', 'ended', 'lastMinute', 'base', ...POWER_ICONS] as const;
	return Object.fromEntries(names.map(name => [
		name,
		element.querySelector<HTMLTemplateElement>(`template[data-icon="${name}"]`)!.content,
	])) as LiveIcons;
}

/** A picture from LaserLiga: without internet (or without a picture) it leaves an empty place, not a broken image. */
function picture(parent: HTMLElement, className: string, src: string): void {
	const image = document.createElement('img');
	image.className = className;
	image.alt = '';
	image.addEventListener('error', () => image.style.visibility = 'hidden');
	image.src = src;
	parent.append(image);
}

const SVG = 'http://www.w3.org/2000/svg';

/** One layer of the flame of a streak. The flicker moves the HTML box around the drawing: browsers composite that. */
function flameLayer(parent: HTMLElement, className: string, path: string): void {
	const svg = document.createElementNS(SVG, 'svg');
	svg.setAttribute('viewBox', '0 0 24 32');
	const shape = document.createElementNS(SVG, 'path');
	shape.setAttribute('d', path);
	svg.append(shape);
	part(parent, 'span', className).append(svg);
}

function flame(parent: HTMLElement): void {
	const element = part(parent, 'span', 'live-flame');
	element.setAttribute('aria-hidden', 'true');
	part(element, 'span', 'live-flame-halo');
	flameLayer(element, 'live-flame-outer', 'M12 0C13 6 17 8 19.500 12C22 15.500 23 18 23 21C23 27.500 18 32 12 32S1 27.500 1 21C1 16 4 13 6 10C6.500 13 7.500 15 9 15.500C8 9 10 4 12 0Z');
	flameLayer(element, 'live-flame-inner', 'M12.500 12C13 16 18 18 18 23.500C18 28 15.500 31 12 31S6 28 6 24C6 21 8 19 9 17.500C9.500 19.500 10.500 20.500 11.500 20.500C10.500 17 11 14.500 12.500 12Z');
	flameLayer(element, 'live-flame-core', 'M12 21C13 23.500 15.500 24.500 15.500 27C15.500 29.500 14 31 12 31S8.500 29.500 8.500 27C8.500 25 10.500 23.500 12 21Z');
}

function createRow(player: LivePlayer, gate: boolean, icons: LiveIcons | undefined): HTMLLIElement {
	const item = document.createElement('li');
	item.className = 'live-rank';
	part(item, 'span', 'live-rank-position');
	const avatar = part(item, 'span', 'live-rank-avatar');
	part(item, 'span', 'live-rank-name');
	if (gate) {
		// The place of the power stays when there is none: nothing moves when one comes or goes.
		part(item, 'span', 'live-rank-power');
		part(item, 'span', 'live-rank-glow');
	}
	const title = part(item, 'span', 'live-rank-title');
	const streak = part(item, 'span', 'live-rank-streak');
	if (gate) {
		flame(streak);
	}
	part(streak, 'b', 'live-rank-streak-count');
	for (const cell of ['hits', 'deaths', 'score'] as const) {
		const element = part(item, 'span', `live-rank-${cell}`);
		// The star follows the score, the other icons lead their counts, as on the results.
		part(element, 'span', 'live-value');
		if (icons) {
			element[cell === 'score' ? 'append' : 'prepend'](icons[cell].cloneNode(true));
		}
	}
	if (gate && player.code) {
		const url = LALIGA_USER + encodeURIComponent(player.code);
		picture(avatar, 'player-avatar', `${url}/avatar`);
		picture(title, 'title', `${url}/title/svg`);
	}
	return item;
}

/** Restarts a CSS animation that hangs on a class. */
function restart(element: HTMLElement, className: string): void {
	element.classList.remove(className);
	void element.offsetWidth;
	element.classList.add(className);
}

function stopDeath(row: Row): void {
	if (row.timer !== null) {
		clearTimeout(row.timer);
		row.timer = null;
	}
	row.element.classList.remove('live-dead', 'live-hit-flash', 'live-respawn');
}

/** The icon of a power; `power` is for one the screens do not know. */
export function powerKind(type: string): typeof POWER_ICONS[number] {
	if (type === 'unknown') {
		return 'bonus';
	}
	return (POWER_ICONS as readonly string[]).includes(type) ? type as typeof POWER_ICONS[number] : 'power';
}

/**
 * The colours a spy's border has: the other team, or all the other teams as segments of equal width. The console does
 * not say which one the spy takes.
 */
function paintSpy(row: HTMLElement, spy: LivePlayer | null, view: LiveView): void {
	const others = spy === null
		? []
		: view.teams.filter(team => team.team !== spy.team).map(team => `var(--team-${view.systemType}-${team.team})`);
	row.classList.toggle('live-spy-one', others.length === 1);
	if (others.length === 0) {
		row.style.removeProperty('--spy');
		return;
	}
	const width = 100 / others.length;
	row.style.setProperty('--spy', others.length === 1
		? others[0]
		: `linear-gradient(90deg, ${others.map((colour, i) => `${colour} ${i * width}% ${(i + 1) * width}%`).join(', ')})`);
}

/** The border and the icon of the power on the pack, until its time is up. */
function showPower(row: Row, player: LivePlayer, view: LiveView, icons: LiveIcons | undefined, receivedAt: number): void {
	if (row.powerTimer !== null) {
		clearTimeout(row.powerTimer);
		row.powerTimer = null;
	}
	const power = player.power ?? null;
	// A frozen picture keeps its power: it stands still.
	const left = power === null || power.left === null || view.hidden ? null : power.left * 1000 - (performance.now() - receivedAt);
	const kind = power === null || (left !== null && left <= 0) ? null : powerKind(power.type);
	const icon = row.element.querySelector<HTMLElement>('.live-rank-power')!;
	if ((icon.dataset.kind ?? '') !== (kind ?? '')) {
		row.element.classList.remove('live-power', ...POWER_ICONS.map(name => `live-power-${name}`));
		icon.dataset.kind = kind ?? '';
		if (kind === null) {
			icon.replaceChildren();
		} else {
			row.element.classList.add('live-power', `live-power-${kind}`);
			icon.replaceChildren(...(icons ? [icons[kind].cloneNode(true)] : []));
		}
	}
	paintSpy(row.element, kind === 'spy' ? player : null, view);
	if (kind !== null && left !== null) {
		row.powerTimer = window.setTimeout(() => {
			row.powerTimer = null;
			row.element.classList.remove('live-power', `live-power-${kind}`, 'live-spy-one');
			icon.dataset.kind = '';
			icon.replaceChildren();
		}, left);
	}
}

function stopRow(row: Row): void {
	stopDeath(row);
	if (row.powerTimer !== null) {
		clearTimeout(row.powerTimer);
		row.powerTimer = null;
	}
	if (row.highlightTimer !== null) {
		clearTimeout(row.highlightTimer);
		row.highlightTimer = null;
	}
}

/** The flashes of the last second in a ranking list, of all its rows together */
const listFlashes = new WeakMap<Element, number[]>();

/**
 * Whether the list of the row may flash `count` times now. The rows stand close and change places, their glow reaches
 * over the next ones: only one budget for the whole list keeps every spot of it within the limit.
 */
function mayFlash(row: Row, count: number): boolean {
	const list = row.element.parentElement;
	if (list === null) {
		return false;
	}
	const recent = listFlashes.get(list) ?? [];
	listFlashes.set(list, recent);
	return takeFlashes(recent, count, performance.now());
}

/**
 * The pack of the player is out: a white flash, the row dimmed for the rest of the time, then the flashes of a respawn.
 * The ranking flashes no more than three times in a second, all its rows together.
 */
function die(row: Row, restMs: number, flash: boolean): void {
	stopDeath(row);
	row.element.classList.add('live-dead');
	if (flash && performance.now() - row.respawnedAt > 1000 && mayFlash(row, 1)) {
		restart(row.element, 'live-hit-flash');
		window.setTimeout(() => row.element.classList.remove('live-hit-flash'), HIT_FLASH_MS);
	}
	row.timer = window.setTimeout(() => {
		row.element.classList.remove('live-dead', 'live-hit-flash');
		row.respawnedAt = performance.now();
		if (mayFlash(row, 2)) {
			restart(row.element, 'live-respawn');
		}
		row.timer = window.setTimeout(() => {
			row.element.classList.remove('live-respawn');
			row.timer = null;
		}, RESPAWN_MS);
	}, restMs);
}

function setValue(row: HTMLElement, cell: string, text: string): void {
	setText(row.querySelector(`.live-rank-${cell} .live-value`)!, text);
}

function fillRow(
	row: Row,
	player: LivePlayer,
	view: LiveView,
	index: number,
	gate: boolean,
	icons: LiveIcons | undefined,
	receivedAt: number,
): void {
	const cell = (name: string) => row.element.querySelector<HTMLElement>(`.live-rank-${name}`)!;
	const position = cell('position');
	const team = `team-${view.systemType}-${player.team}`;
	// The staff panel shows the team in the box of the position; the gate colours the name, as its results do.
	setClass(position, gate ? 'live-rank-position' : `live-rank-position text-bg-${team}`);
	setText(position, `${player.position ?? index + 1}${gate ? '.' : ''}`);
	const name = cell('name');
	setClass(name, gate ? `live-rank-name text-${team}` : 'live-rank-name');
	const shown = playerName(player);
	setText(name, shown);
	name.style.setProperty('--length', String(shown.length));
	row.element.style.setProperty('--pack', `var(--team-${view.systemType}-${player.team})`);

	// A finished game has no running streak.
	const streak = view.phase === 'playing' && player.streak >= STREAK_SHOWN ? player.streak : 0;
	const streakCell = cell('streak');
	const tier = STREAK_TIERS.filter(from => streak >= from).length;
	setClass(streakCell, `live-rank-streak live-streak-${tier}`);
	setText(cell('streak-count'), streak > 0 ? String(streak) : '');

	setValue(row.element, 'hits', String(player.hits));
	setValue(row.element, 'deaths', String(player.deaths));
	setValue(row.element, 'score', scoreText(player.score));
	const score = cell('score');
	const medal = ['text-gold', 'text-dark-silver', 'text-bronze'][index];
	setClass(score, `live-rank-score${gate && medal ? ` ${medal}` : ''}${(player.score ?? 0) < 0 ? ' text-danger' : ''}`);
	score.classList.toggle('live-no-score', player.score === null);

	const before = row.player;
	if (before !== null && !view.hidden) {
		const highlight = player.hits > before.hits ? 'scored' : !gate && player.deaths > before.deaths ? 'was-hit' : null;
		if (highlight !== null) {
			// One timer: an earlier hit's one must not put the light out, to be lit again by the next.
			if (row.highlightTimer !== null) {
				clearTimeout(row.highlightTimer);
			}
			row.element.classList.remove('scored', 'was-hit');
			row.element.classList.add(highlight);
			row.highlightTimer = window.setTimeout(() => row.element.classList.remove(highlight), HIGHLIGHT_MS);
		}
	}
	row.player = player;

	if (!gate) {
		return;
	}
	showPower(row, player, view, icons, receivedAt);
	// A frozen picture stands still: nobody dies or returns under the blur.
	if (view.phase !== 'playing' || view.hidden) {
		stopDeath(row);
		return;
	}
	const hitAt = player.hitAt ?? null;
	if (hitAt !== row.hitAt) {
		row.hitAt = hitAt;
		const rest = (player.deadFor ?? 0) * 1000 - (performance.now() - receivedAt);
		if (rest >= DEAD_MIN_MS) {
			// The first drawing of a row dims without the flash: the hit is not new.
			die(row, rest, before !== null);
		}
	}
}

export interface RankingOptions {
	/** The gate screen: LaserLiga pictures, coloured names, flames and the death of a pack */
	gate?: boolean,
	/** The icons of hits, deaths and score */
	icons?: LiveIcons,
	/** Players in two columns from this many on (the gate only) */
	twoColumnsFrom?: number,
	/** `performance.now()` when the view arrived */
	receivedAt?: number,
}

/** One column holds up to 12 players, with their titles. */
export const TWO_COLUMNS_FROM = 13;

/** Draw the players in their order, with hits, deaths and the approximate score. */
export function renderRanking(list: HTMLElement, view: LiveView | null, labels: LiveLabels, options: RankingOptions = {}): void {
	const gate = options.gate ?? false;
	const players = view?.players ?? [];
	const game = view === null ? '' : `${view.systemId}/${view.run}/${view.gameSeq}`;
	let rows = rankingRows.get(list);
	if (rows === undefined || list.dataset.game !== game) {
		rows?.forEach(stopRow);
		rows = new Map();
		rankingRows.set(list, rows);
		list.dataset.game = game;
		delete list.dataset.seats;
		list.style.removeProperty('--rows');
		list.replaceChildren();
	}

	if (view === null || players.length === 0) {
		if (list.querySelector('.live-empty') === null) {
			rows.forEach(stopRow);
			rows.clear();
			const empty = document.createElement('li');
			empty.className = 'live-empty';
			empty.textContent = labels['noRanking'] ?? '';
			list.replaceChildren(empty);
		}
		return;
	}
	list.querySelector('.live-empty')?.remove();

	const places = new Map<number, { top: number, left: number }>();
	rows.forEach((row, vest) => places.set(vest, {top: row.element.offsetTop, left: row.element.offsetLeft}));

	if (gate) {
		// Room for everybody who has been in the game, so that the block does not move when the list changes.
		const seats = Math.max(players.length, Number(list.dataset.seats ?? 0));
		list.dataset.seats = String(seats);
		const columns = seats >= (options.twoColumnsFrom ?? TWO_COLUMNS_FROM) ? 2 : 1;
		const rows = Math.ceil(seats / columns);
		list.classList.toggle('live-cols-2', columns === 2);
		list.style.setProperty('--rows', String(rows));
	}

	const present = new Set<number>();
	players.forEach((player, index) => {
		present.add(player.vest);
		let row = rows.get(player.vest);
		// The account of a player may be known only after the row is there.
		if (row === undefined || (gate && row.player !== null && row.player.code !== player.code)) {
			if (row) {
				stopRow(row);
				row.element.remove();
			}
			row = {
				element: createRow(player, gate, options.icons),
				player: null,
				hitAt: null,
				timer: null,
				powerTimer: null, highlightTimer: null,
				respawnedAt: -Infinity,
			};
			rows.set(player.vest, row);
			list.append(row.element);
		}
		// The rows change places by their order only: an element moved in the document restarts its animations.
		row.element.style.order = String(index);
		// The last of an odd number in two columns stands in the middle.
		row.element.classList.toggle('live-rank-alone', index === players.length - 1 && index % 2 === 0 && list.classList.contains('live-cols-2'));
		fillRow(row, player, view, index, gate, options.icons, options.receivedAt ?? performance.now());
	});
	rows.forEach((row, vest) => {
		if (!present.has(vest)) {
			stopRow(row);
			row.element.remove();
			rows.delete(vest);
		}
	});

	if (view.hidden || matchMedia('(prefers-reduced-motion: reduce)').matches) {
		return;
	}
	places.forEach((place, vest) => {
		const element = rows.get(vest)?.element;
		if (element && (element.offsetTop !== place.top || element.offsetLeft !== place.left)) {
			element.animate(
				[
					{transform: `translate(${place.left - element.offsetLeft}px, ${place.top - element.offsetTop}px)`},
					{transform: 'translate(0, 0)'},
				],
				{duration: MOVE_MS, easing: 'ease'},
			);
		}
	});
}

/** The teams with their approximate scores (hits while the score is unknown). */
export function renderTeams(box: HTMLElement, view: LiveView | null, labels: LiveLabels, icons?: LiveIcons): void {
	const teams = view?.teams ?? [];
	box.classList.toggle('d-none', teams.length === 0);
	const signature = `${view?.systemType ?? ''}|${view?.hidden}|${view?.frozen}|${JSON.stringify(teams)}`;
	if (box.dataset.signature === signature) {
		return;
	}
	box.dataset.signature = signature;

	const value = (team: LiveTeam) => team.score ?? team.hits;
	const top = Math.max(1, ...teams.map(value));

	box.replaceChildren(...teams.map(team => {
		const item = document.createElement('div');
		item.className = `live-team text-bg-team-${view?.systemType}-${team.team}`;
		part(item, 'span', 'live-team-name').textContent = team.name;
		if (view?.hidden && !view.frozen) {
			return item;
		}
		const score = part(item, 'span', 'live-team-score');
		// Without the rules the teams compare by hits, and say so: by the icon on the gate, in words on the panel.
		part(score, 'span', 'live-value').textContent = team.score !== null
			? scoreText(team.score)
			: icons ? String(team.hits) : `${labels['hitsColumn'] ?? ''}: ${team.hits}`;
		if (icons) {
			score.append(icons[team.score === null ? 'hits' : 'score'].cloneNode(true));
		}
		part(item, 'span', 'live-team-bar').style.transform = `scaleX(${Math.max(0, value(team) / top)})`;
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
 * Draw the latest hits and what happened among them, newest first by the time of the game: who hit whom, by name when
 * the ranking knows the vest.
 */
export function renderHits(
	list: HTMLElement,
	hits: LiveHit[],
	view: LiveView | null,
	labels: LiveLabels,
	max: number,
	events: LiveNotice[] = [],
	icons?: LiveIcons,
): void {
	// Hits arrive out of order (a pack uploads late). What happened stands above the hit that made it.
	const latest: (LiveHit | LiveNotice)[] = [...hits, ...events]
		.sort((a, b) => b.t - a.t || b.seq - a.seq || Number('kind' in b) - Number('kind' in a))
		.slice(0, max);
	const keys = latest.map(logKey);
	const signature = `${view?.systemType ?? ''}|${view?.players.length ?? 0}|${keys.join('|')}`;
	if (list.dataset.signature === signature) {
		return;
	}
	// The rows drawn before stay the elements they are: a row lights up once, and nothing restarts it.
	const before = list.dataset.signature === undefined
		? null
		: new Map([...list.querySelectorAll<HTMLElement>(':scope > [data-key]')].map(item => [item.dataset.key!, item]));
	list.dataset.signature = signature;
	if (latest.length === 0) {
		const empty = document.createElement('li');
		empty.className = 'live-empty';
		empty.textContent = labels['noHits'] ?? '';
		list.replaceChildren(empty);
		return;
	}
	const now = performance.now();
	const flash = logFlashes(before === null ? null : new Set(before.keys()), keys, now, Number(list.dataset.flashedAt ?? -Infinity));
	if (flash) {
		list.dataset.flashedAt = String(now);
	}

	const names = new Map(view?.players.map(player => [player.vest, player]) ?? []);
	// With more than one mine in the log, each shows its number.
	const mines = new Set(latest.flatMap(entry => 'kind' in entry ? [] : [entry.shooter, entry.target])
		.filter(unit => unit >= FIRST_MINE));
	const person = (vest: number, team: number | null): HTMLElement => {
		if (vest >= FIRST_MINE) {
			const mine = document.createElement('span');
			mine.className = 'live-hit-player live-hit-mine';
			const name = view?.mines?.[vest];
			mine.textContent = name ?? labels['mine'] ?? '';
			if (name === undefined && mines.size > 1) {
				part(mine, 'small', 'live-hit-mine-number').textContent = String(vest);
			}
			return mine;
		}
		const player = names.get(vest);
		const element = document.createElement('span');
		element.className = 'live-hit-player';
		const teamIndex = player?.team ?? team;
		if (teamIndex !== null && view) {
			element.classList.add(`text-team-${view.systemType}-${teamIndex}`);
		}
		element.textContent = playerName({name: player?.name ?? '', vest});
		element.style.setProperty('--length', String(element.textContent.length));
		return element;
	};

	const items = latest.map((entry, i) => {
		const old = before?.get(keys[i]);
		const item = old ?? document.createElement('li');
		item.dataset.key = keys[i];
		const lit = old?.classList.contains('live-hit-new') || (flash && !old);
		item.replaceChildren();
		const time = part(item, 'span', 'live-hit-time');
		time.textContent = entry.t < 0 ? '-' + formatClock(-entry.t) : formatClock(entry.t);
		if ('kind' in entry) {
			item.className = 'live-hit live-event';
			item.dataset.kind = entry.kind;
			if (entry.team !== null && view) {
				item.style.setProperty('--pack', `var(--team-${view.systemType}-${entry.team})`);
			}
			const sign = part(item, 'span', 'live-event-icon');
			if (icons) {
				sign.append(icons[entry.kind].cloneNode(true));
			}
			part(item, 'span', 'live-event-text').textContent = entry.text;
		} else {
			item.className = 'live-hit';
			const who = part(item, 'span', 'live-hit-who');
			who.append(person(entry.shooter, null));
			const target = part(who, 'span', 'live-hit-target');
			part(target, 'span', 'live-hit-arrow').textContent = '→';
			target.append(person(entry.target, entry.targetTeam));
		}
		item.classList.toggle('live-hit-new', lit === true);
		return item;
	});
	// Only the new rows go in, where they belong; moving a row would start its light again.
	const keep = new Set<Element>(items);
	[...list.children].filter(child => !keep.has(child)).forEach(child => child.remove());
	let next = list.firstElementChild;
	for (const item of items) {
		if (item === next) {
			next = item.nextElementSibling;
		} else {
			list.insertBefore(item, next);
		}
	}
}

export function renderPhase(element: HTMLElement, snapshot: LiveSnapshot | null, labels: LiveLabels): void {
	const view = snapshot?.view ?? null;
	setText(element, phaseLabel(view, labels));
	element.dataset.phase = view?.phase ?? 'none';
}
