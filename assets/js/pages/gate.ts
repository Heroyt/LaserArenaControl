import EventServerInstance from '../EventServer';
import {initContent, loadContent, replaceTipsWithHighlights, tipsRotations} from '../components/gate';

import {gameTimer} from '../includes/gameTimer';

export let reloadTimeout: { timeout: null | NodeJS.Timeout } = {timeout: null};
export default function initGate() {

	if (reloadTimer && reloadTimer > 0) {
		reloadTimeout.timeout = setTimeout(() => {
			loadContent(window.location.pathname + window.location.search, reloadTimeout);
		}, reloadTimer * 1000);
	}

	// Events of the arena
	const reload = () => {
		loadContent(window.location.pathname + window.location.search, reloadTimeout);
	};
	EventServerInstance.addEventListener(['game-imported', 'game-started', 'game-loaded', 'gate-reload'], reload);
	// Events sent while the hub was unreachable are gone
	EventServerInstance.addReconnectListener(reload);

	// A screen that knows it is out of date (the live screen of a game that is over) asks for a reload itself.
	document.addEventListener('gate-reload-request', () => {
		loadContent(window.location.pathname + window.location.search, reloadTimeout);
	});

	const content = document.querySelector<HTMLDivElement>('main .content');
	if (content) {
		initContent(content);
	}
	tipsRotations();
	gameTimer();
	replaceTipsWithHighlights();
}