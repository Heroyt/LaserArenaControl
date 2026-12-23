import {HubLiveSource, LiveSource, LiveSnapshot, clockSeconds, formatClock} from '../../includes/liveFeed';
import {clockLabel, LiveLabels, readLabels, renderPhase, renderRanking, renderTeams, renderWarnings} from '../../includes/liveRender';

/** What `GET /api/agents` says of one system. */
interface AgentState {
	system: { id: number, name: string },
	state: 'none' | 'offline' | 'online',
	agent: string | null,
	lastSeenAt: string | null,
}

const AGENTS_EVERY_MS = 5000;

function find<T extends HTMLElement>(root: HTMLElement, name: string): T | null {
	return root.querySelector<T>(`[data-live="${name}"]`);
}

/**
 * The operator panel of the game control page (LAC-91): the connection of the agent of the system, and the live game it
 * reports: phase, remaining time, ranking and how much of the feed was lost. Hidden for a system without an agent that
 * has never sent anything.
 */
export function initLivePanel(): void {
	const root = document.getElementById('live-game-panel');
	const systemId = parseInt(root?.dataset.system ?? '');
	if (!root || isNaN(systemId)) {
		return;
	}
	const labels: LiveLabels = readLabels(root);

	let snapshot: LiveSnapshot | null = null;
	let agent: AgentState | null = null;
	let failed = false;
	// The body unfolds with a game in the arena and folds away without one, until the operator decides otherwise.
	let foldedByOperator: boolean | null = null;

	const draw = () => {
		const view = snapshot?.view ?? null;
		const state = agent?.state ?? 'none';
		// Nothing to show for a system that has no agent and no feed.
		root.classList.toggle('d-none', state === 'none' && snapshot?.lastSeq == null && !failed);

		const connection = find(root, 'agent-state');
		if (connection) {
			connection.textContent = failed ? labels['unavailable'] ?? '' : labels[`agent.${state}`] ?? state;
			connection.dataset.state = failed ? 'failed' : state;
		}
		const agentName = find(root, 'agent-name');
		if (agentName) {
			agentName.textContent = agent?.agent ?? '';
		}

		const phase = find(root, 'phase');
		if (phase) {
			renderPhase(phase, snapshot, labels);
		}
		const ranking = find(root, 'ranking');
		if (ranking) {
			renderRanking(ranking, view, labels);
		}
		const teams = find(root, 'teams');
		if (teams) {
			renderTeams(teams, view, labels);
		}
		const warnings = find(root, 'warnings');
		if (warnings) {
			// A finished or forgotten game is not "interrupted", only one on the screen.
			renderWarnings(warnings, view?.shown ? view : null, labels, false);
		}
		const set = (name: string, value: number | null | undefined) => {
			const element = find(root, name);
			if (element) {
				element.textContent = value === null || value === undefined ? '–' : String(value);
			}
		};
		set('hit-count', view?.hits);
		set('lost', snapshot?.lostEvents);
		set('dropped', snapshot?.dropped);
		set('merged', snapshot?.merged);
		find(root, 'lost-row')?.classList.toggle('text-danger', (snapshot?.lostEvents ?? 0) > 0);
		find(root, 'dropped-row')?.classList.toggle('text-danger', (snapshot?.dropped ?? 0) > 0);
		foldBody(foldedByOperator ?? !view?.shown);
		drawClock();
	};

	const foldBody = (folded: boolean) => {
		find(root, 'body')?.classList.toggle('d-none', folded);
		find(root, 'toggle')?.setAttribute('aria-expanded', String(!folded));
	};

	const drawClock = () => {
		const wrapper = find(root, 'clock-wrapper');
		const time = find(root, 'clock');
		const label = find(root, 'clock-label');
		if (!wrapper || !time || !label) {
			return;
		}
		const clock = snapshot ? clockSeconds(snapshot) : null;
		wrapper.classList.toggle('d-none', clock === null);
		if (clock !== null) {
			label.textContent = clockLabel(clock.kind, labels);
			time.textContent = formatClock(clock.seconds);
		}
	};

	// A system without an agent has no feed: the live state is polled only once an agent is registered for it.
	let source: LiveSource | null = null;
	const startSource = () => {
		if (source !== null) {
			return;
		}
		source = new HubLiveSource(systemId, {intervalMs: 2000, withHits: false, pauseWhenHidden: true, full: true});
		source.start(next => {
			snapshot = next;
			failed = false;
			draw();
		}, () => {
			failed = true;
			draw();
		});
	};
	setInterval(drawClock, 500);

	const loadAgents = async () => {
		if (document.hidden) {
			return;
		}
		try {
			const response = await fetch('/api/agents', {headers: {'Accept': 'application/json'}, cache: 'no-store'});
			if (!response.ok) {
				return;
			}
			const body = await response.json() as { agents: AgentState[] };
			agent = body.agents.find(candidate => candidate.system.id === systemId) ?? null;
			if (agent !== null && agent.state !== 'none') {
				startSource();
			}
			draw();
		} catch {
			// The live poll reports a broken connection; the connection state keeps its last value.
		}
	};
	loadAgents();
	setInterval(loadAgents, AGENTS_EVERY_MS);

	// The state in the header stays when the body is folded away.
	find<HTMLButtonElement>(root, 'toggle')?.addEventListener('click', () => {
		const body = find(root, 'body');
		foldedByOperator = !(body?.classList.contains('d-none') ?? false);
		foldBody(foldedByOperator);
	});
}
