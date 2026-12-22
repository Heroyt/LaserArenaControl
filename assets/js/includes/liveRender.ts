import {formatClock, LiveHit, LiveSnapshot, LiveView} from './liveFeed';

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

/**
 * Draw the ranking (who stands where, the bus carries no scores) as a list. Redraws only when it changed.
 * @param max Show at most this many players
 */
export function renderRanking(list: HTMLElement, view: LiveView | null, labels: LiveLabels, max: number = 0): void {
	const players = view?.players ?? [];
	const shown = max > 0 ? players.slice(0, max) : players;
	const signature = `${view?.systemType ?? ''}|${JSON.stringify(shown)}`;
	if (list.dataset.signature === signature) {
		return;
	}
	list.dataset.signature = signature;

	if (shown.length === 0) {
		const empty = document.createElement('li');
		empty.className = 'live-empty';
		empty.textContent = labels['noRanking'] ?? '';
		list.replaceChildren(empty);
		return;
	}

	list.replaceChildren(...shown.map((player, index) => {
		const item = document.createElement('li');
		item.className = 'live-rank';
		const position = document.createElement('span');
		position.className = `live-rank-position text-bg-team-${view?.systemType}-${player.team}`;
		position.textContent = String(player.position ?? index + 1);
		const name = document.createElement('span');
		name.className = 'live-rank-name';
		name.textContent = player.name;
		const vest = document.createElement('span');
		vest.className = 'live-rank-vest';
		vest.textContent = String(player.vest);
		item.append(position, name, vest);
		return item;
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
		item.className = 'live-hit';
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
